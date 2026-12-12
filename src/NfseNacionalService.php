<?php

namespace R2soft\NfseNacional;

/**
 * Emissão e consulta de NFS-e na Sefin Nacional com o mesmo contrato do
 * R2soft\MegasoftNfse\MegasoftNfseService, para o consumer trocar de provedor sem mudar o fluxo.
 *
 * Recusa da Sefin (4xx) é conclusiva. Sem resposta (rede, timeout, 5xx) devolve a mensagem
 * começando por SEM_RESPOSTA: o consumer então consulta a DPS antes de gravar erro.
 */
class NfseNacionalService
{
    public const SEM_RESPOSTA = 'Sem resposta da Sefin: ';

    /** @var callable */
    private $fabricaCliente;
    /** @var callable */
    private $relogio;
    /** @var callable|null fn(string $mensagem, array $contexto): void — avisos operacionais, sem dado sensível */
    private $aviso;

    /**
     * $aviso (opcional): recebe avisos operacionais, hoje só o reenvio em 1.02 da rede de segurança.
     * O contexto não leva CPF/CNPJ, número, chave nem XML; ligue no logger da aplicação (ex.: Log::warning).
     */
    public function __construct(?callable $fabricaCliente = null, ?callable $relogio = null, ?callable $aviso = null)
    {
        $this->aviso = $aviso;
        $this->fabricaCliente = $fabricaCliente ?? static function (string $ambiente, string $pfx, string $senha): SefinClient {
            return new SefinClient($ambiente, $pfx, $senha);
        };
        $this->relogio = $relogio ?? static function (): \DateTimeImmutable {
            return new \DateTimeImmutable('now');
        };
    }

    /**
     * Leiaute da DPS e dos eventos: $config['leiaute'] ('1.01' ou '1.02'). Sem a chave, 1.01 em qualquer
     * ambiente, igual à 1.5: quem já usa o pacote não muda de comportamento ao atualizar. A produção restrita
     * só aceita 1.02 desde 07/12/2026, então quem emite nela deve passar 'leiaute' => '1.02'.
     */
    public static function leiaute(array $config): string
    {
        $leiaute = trim((string) ($config['leiaute'] ?? ''));
        if ($leiaute === '') {
            return Dps::LEIAUTE_101;
        }
        Dps::validarLeiaute($leiaute);
        return $leiaute;
    }

    public function emitir(array $config, array $dados): array
    {
        $ambiente = (string) ($config['ambiente'] ?? 'hom');
        $leiaute  = self::leiaute($config);
        [$pfx, $senha] = self::certificado($config);
        $assinador = new AssinadorXml($pfx, $senha);
        $agora     = ($this->relogio)();
        $xmlEnvio  = $assinador->assinar(Dps::xml($dados, $ambiente, $agora, false, $leiaute));
        $cliente   = ($this->fabricaCliente)($ambiente, $pfx, $senha);

        try {
            [$status, $json] = $cliente->enviarDps($xmlEnvio);
            // 1.01 com a Sefin já no esquema da reforma tributária: a DPS foi recusada (não virou nota),
            // então reenviar uma vez, com o mesmo Id, no leiaute novo. No 1.02 a forma já é essa.
            // Com o reenvio ligado e a versão já recusada na primeira resposta, o RTC 1.01 seria recusado
            // de novo: pular direto para o 1.02 abaixo.
            $versaoRecusada = self::reenvioLigado($config) && self::recusouVersao($status, $json);
            if ($leiaute === Dps::LEIAUTE_101 && !$versaoRecusada && self::pedeLeiauteRtc($status, $json)) {
                $xmlEnvio = $assinador->assinar(Dps::xml($dados, $ambiente, $agora, true));
                [$status, $json] = $cliente->enviarDps($xmlEnvio);
            }
            // Rede de segurança opcional ('reenvio_leiaute_1_02' => true): o 1.01 foi recusado pela versão
            // (E1235 em TVerNFSe). A recusa de esquema não gera nota, então reenviar uma vez,
            // com o mesmo Id (mesmo número e série), no 1.02. Desligada por padrão, como na 1.5.
            if ($leiaute === Dps::LEIAUTE_101 && self::reenvioLigado($config) && self::recusouVersao($status, $json)) {
                $this->avisar(
                    'nfse-nacional: Sefin recusou a versão 1.01 (E1235 em TVerNFSe); DPS reenviada uma vez no leiaute 1.02',
                    ['evento' => 'reenvio_leiaute_102', 'ambiente' => $ambiente, 'de' => Dps::LEIAUTE_101, 'para' => Dps::LEIAUTE_102, 'codigo' => 'E1235']
                );
                $xmlEnvio = $assinador->assinar(Dps::xml($dados, $ambiente, $agora, false, Dps::LEIAUTE_102));
                [$status, $json] = $cliente->enviarDps($xmlEnvio);
            }
        } catch (SefinSemResposta $e) {
            return self::falha($xmlEnvio, self::SEM_RESPOSTA . $e->getMessage());
        }

        if ($status >= 200 && $status < 300 && !empty($json['chaveAcesso'])) {
            $chave = (string) $json['chaveAcesso'];
            $xml   = self::xmlDaResposta($json) ?? self::buscarXml($cliente, $chave);
            return [
                'sucesso'            => true,
                'numero_nfse'        => $xml !== null ? self::numeroNfse($xml) : null,
                'codigo_verificacao' => $chave,
                'xml_envio'          => $xmlEnvio,
                'xml_retorno'        => $xml ?? json_encode($json),
                'mensagem'           => null,
            ];
        }
        if ($status >= 400 && $status < 500) {
            $erros = self::errosDe($json);
            return self::falha(
                $xmlEnvio,
                $erros ? self::mensagemErros($erros) : "Sefin recusou a requisição: HTTP {$status}",
                $json !== null ? json_encode($json, JSON_UNESCAPED_UNICODE) : ''
            );
        }
        return self::falha($xmlEnvio, self::SEM_RESPOSTA . "HTTP {$status}");
    }

    public function cancelar(array $config, array $dados): array
    {
        $ambiente = (string) ($config['ambiente'] ?? 'hom');
        [$pfx, $senha] = self::certificado($config);
        $agora    = ($this->relogio)();
        $chave    = preg_replace('/\D/', '', (string) ($dados['chave'] ?? ''));
        $xml      = PedidoCancelamento::xml(
            $chave,
            (string) ($dados['prestador_cpf_cnpj'] ?? ''),
            (int) ($dados['motivo_codigo'] ?? 0),
            (string) ($dados['motivo_texto'] ?? ''),
            $ambiente,
            $agora,
            self::leiaute($config)
        );
        $assinado = (new AssinadorXml($pfx, $senha))->assinar($xml, 'infPedReg');
        $cliente  = ($this->fabricaCliente)($ambiente, $pfx, $senha);

        try {
            [$status, $json] = $cliente->registrarEvento($chave, $assinado);
        } catch (SefinSemResposta $e) {
            return self::cancelamento(false, $assinado, '', self::SEM_RESPOSTA . $e->getMessage());
        }

        if ($status >= 200 && $status < 300) {
            $xmlEvento = self::xmlEvento($json);
            return self::cancelamento(
                true,
                $assinado,
                $xmlEvento !== null ? $xmlEvento : (string) json_encode($json, JSON_UNESCAPED_UNICODE),
                null
            );
        }
        if ($status >= 400 && $status < 500) {
            $erros = self::errosDe($json);
            return self::cancelamento(
                false,
                $assinado,
                $json !== null ? json_encode($json, JSON_UNESCAPED_UNICODE) : '',
                $erros ? self::mensagemErros($erros) : "Sefin recusou o cancelamento: HTTP {$status}"
            );
        }
        return self::cancelamento(false, $assinado, '', self::SEM_RESPOSTA . "HTTP {$status}");
    }

    public function consultar(array $config, array $dados): array
    {
        $ambiente = (string) ($config['ambiente'] ?? 'hom');
        [$pfx, $senha] = self::certificado($config);
        $cliente = ($this->fabricaCliente)($ambiente, $pfx, $senha);
        $idDps   = Dps::id(
            (string) ($dados['codigo_municipio'] ?? ''),
            (string) ($dados['prestador_tipo'] ?? 'CNPJ'),
            (string) ($dados['prestador_cpf_cnpj'] ?? ''),
            preg_replace('/\D/', '', (string) ($dados['serie'] ?? '')) ?: Dps::SERIE_PADRAO,
            (string) ($dados['numero_rps'] ?? '')
        );

        try {
            [$status, $json] = $cliente->consultarDps($idDps);
        } catch (SefinSemResposta $e) {
            return self::consulta(null, null, null, null, self::SEM_RESPOSTA . $e->getMessage());
        }
        if ($status === 404) {
            return self::consulta(false, null, null, null, "DPS {$idDps} não virou NFS-e na Sefin.");
        }
        if ($status !== 200 || empty($json['chaveAcesso'])) {
            return self::consulta(null, null, null, null, "Consulta da DPS {$idDps}: HTTP {$status}");
        }
        $chave = (string) $json['chaveAcesso'];
        $xml   = self::buscarXml($cliente, $chave);
        return self::consulta(true, $xml !== null ? self::numeroNfse($xml) : null, $chave, $xml, null);
    }

    /**
     * Eventos que cancelam a NFS-e (TSCodigoEventoNFSe do leiaute 1.01): cancelamento pelo emitente,
     * cancelamento por substituição e cancelamento deferido por análise fiscal.
     */
    private const EVENTOS_CANCELAMENTO = [
        PedidoCancelamento::CODIGO_EVENTO => 'NFS-e cancelada na Sefin.',
        '105102'                          => 'NFS-e cancelada por substituição na Sefin.',
        '105104'                          => 'NFS-e cancelada por análise fiscal na Sefin.',
    ];

    /**
     * A NFS-e foi cancelada? Consulta na Sefin os eventos que cancelam a nota (101101, 105102 e 105104).
     * true: algum deles veio com o grupo e{codigo}. false: os três responderam 404.
     * null em qualquer outro caso, para o chamador não marcar nem desmarcar nada.
     *
     * @return array{cancelada: ?bool, mensagem: ?string}
     */
    public function situacaoCancelamento(array $config, string $chave): array
    {
        $ambiente = (string) ($config['ambiente'] ?? 'hom');
        [$pfx, $senha] = self::certificado($config);
        $cliente = ($this->fabricaCliente)($ambiente, $pfx, $senha);

        $inconclusivo = null;
        foreach (self::EVENTOS_CANCELAMENTO as $codigo => $mensagem) {
            $codigo = (string) $codigo;
            try {
                [$status, $json] = $cliente->consultarEventos($chave, $codigo);
            } catch (SefinSemResposta $e) {
                $inconclusivo = $inconclusivo ?? self::SEM_RESPOSTA . $e->getMessage();
                continue;
            }
            if ($status === 200 && self::temEvento(is_array($json) ? $json : [], $codigo)) {
                return ['cancelada' => true, 'mensagem' => $mensagem];
            }
            if ($status !== 404) {
                $inconclusivo = $inconclusivo ?? "Consulta de eventos da NFS-e: HTTP {$status}";
            }
        }
        if ($inconclusivo !== null) {
            return ['cancelada' => null, 'mensagem' => $inconclusivo];
        }
        return ['cancelada' => false, 'mensagem' => 'Nenhum evento de cancelamento na Sefin.'];
    }

    /**
     * XML assinado da NFS-e pela chave de acesso (GET /nfse/{chave} na Sefin). Serve para gerar o
     * DANFSe de nota cancelada, cujo XML guardado foi trocado pelo do evento de cancelamento.
     *
     * @return string|null o XML, ou null quando a Sefin não devolve a nota ou não responde
     */
    public function xmlNfse(array $config, string $chave): ?string
    {
        [$pfx, $senha] = self::certificado($config);
        $cliente = ($this->fabricaCliente)((string) ($config['ambiente'] ?? 'hom'), $pfx, $senha);
        return self::buscarXml($cliente, $chave);
    }

    /** @return array{0: string, 1: string} */
    private static function certificado(array $config): array
    {
        $pfx = (string) ($config['certificado_conteudo'] ?? '');
        if ($pfx === '') {
            throw new NfseNacionalException('Certificado A1 não configurado para a empresa.');
        }
        return [$pfx, (string) ($config['certificado_senha'] ?? '')];
    }

    private static function buscarXml(SefinClient $cliente, string $chave): ?string
    {
        try {
            [$status, $json] = $cliente->consultarNfse($chave);
        } catch (SefinSemResposta $e) {
            return null;
        }
        return $status === 200 && is_array($json) ? self::xmlDaResposta($json) : null;
    }

    private static function xmlDaResposta(?array $json): ?string
    {
        return self::xmlGzip($json['nfseXmlGZipB64'] ?? null);
    }

    private static function xmlEvento(?array $json): ?string
    {
        return self::xmlGzip($json['eventoXmlGZipB64'] ?? null);
    }

    private static function xmlGzip(?string $b64): ?string
    {
        if ($b64 === null || $b64 === '') {
            return null;
        }
        $xml = @gzdecode((string) base64_decode($b64, true));
        return $xml === false || $xml === '' ? null : $xml;
    }

    /**
     * Algum evento gzip-base64 da resposta (chaves terminadas em XmlGZipB64) traz o grupo e{codigo}?
     * Procura o elemento, não o texto do código, que também pode aparecer dentro da chave de acesso.
     */
    private static function temEvento(array $json, string $codigo): bool
    {
        foreach ($json as $campo => $valor) {
            if (is_array($valor)) {
                if (self::temEvento($valor, $codigo)) {
                    return true;
                }
                continue;
            }
            if (is_string($campo) && substr($campo, -10) === 'XmlGZipB64' && is_string($valor)) {
                $conteudo = @gzdecode((string) base64_decode($valor, true));
                if (is_string($conteudo) && preg_match('/<(?:[A-Za-z_][\w.-]*:)?e' . preg_quote($codigo, '/') . '[\s>\/]/', $conteudo) === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Erros de recusa da Sefin: aceita 'erros', 'Erros' e 'erro' (singular),
     * que pode ser uma lista de erros ou um único objeto. Devolve sempre lista ou null.
     */
    private static function errosDe(?array $json): ?array
    {
        foreach (['erros', 'Erros', 'erro'] as $campo) {
            if (isset($json[$campo]) && is_array($json[$campo]) && $json[$campo] !== []) {
                return isset($json[$campo][0]) ? $json[$campo] : [$json[$campo]];
            }
        }
        return null;
    }

    private static function numeroNfse(string $xml): ?string
    {
        $doc = new \DOMDocument();
        if (!@$doc->loadXML($xml)) {
            return null;
        }
        $no = $doc->getElementsByTagNameNS(Dps::NS, 'nNFSe')->item(0);
        return $no ? trim($no->textContent) : null;
    }

    private function avisar(string $mensagem, array $contexto): void
    {
        if ($this->aviso === null) {
            return;
        }
        // O aviso é só operacional: falha no logger da aplicação não pode impedir o reenvio nem vazar do emitir().
        try {
            ($this->aviso)($mensagem, $contexto);
        } catch (\Throwable $e) {
        }
    }

    private static function reenvioLigado(array $config): bool
    {
        return ($config['reenvio_leiaute_1_02'] ?? false) === true;
    }

    /** E1235 (esquema) no atributo versao (tipo TVerNFSe): a Sefin já exige o leiaute 1.02. */
    private static function recusouVersao(int $status, ?array $json): bool
    {
        if ($status !== 400) {
            return false;
        }
        foreach (self::errosDe($json) ?? [] as $e) {
            $codigo = $e['Codigo'] ?? $e['codigo'] ?? '';
            $texto  = ($e['Complemento'] ?? $e['complemento'] ?? '') . ' ' . ($e['Descricao'] ?? $e['descricao'] ?? '');
            if ($codigo === 'E1235' && (strpos($texto, 'TVerNFSe') !== false || strpos($texto, "'versao'") !== false)) {
                return true;
            }
        }
        return false;
    }

    /** E1235 (esquema) apontando finNFSe: a Sefin já valida pelo leiaute da reforma tributária. */
    private static function pedeLeiauteRtc(int $status, ?array $json): bool
    {
        if ($status !== 400) {
            return false;
        }
        foreach ($json['erros'] ?? $json['Erros'] ?? [] as $e) {
            $codigo = $e['Codigo'] ?? $e['codigo'] ?? '';
            $texto  = ($e['Complemento'] ?? $e['complemento'] ?? '') . ' ' . ($e['Descricao'] ?? $e['descricao'] ?? '');
            if ($codigo === 'E1235' && strpos($texto, 'finNFSe') !== false) {
                return true;
            }
        }
        return false;
    }

    private static function mensagemErros(array $erros): string
    {
        $partes = [];
        foreach ($erros as $e) {
            $codigo      = $e['Codigo'] ?? $e['codigo'] ?? '';
            $descricao   = $e['Descricao'] ?? $e['descricao'] ?? '';
            $complemento = $e['Complemento'] ?? $e['complemento'] ?? '';
            $partes[]    = trim("{$codigo} – {$descricao}") . ($complemento !== '' ? " ({$complemento})" : '');
        }
        return implode('; ', $partes);
    }

    private static function falha(string $xmlEnvio, string $mensagem, string $xmlRetorno = ''): array
    {
        return [
            'sucesso'            => false,
            'numero_nfse'        => null,
            'codigo_verificacao' => null,
            'xml_envio'          => $xmlEnvio,
            'xml_retorno'        => $xmlRetorno,
            'mensagem'           => $mensagem,
        ];
    }

    private static function cancelamento(bool $sucesso, string $xmlEnvio, string $xmlRetorno, ?string $mensagem): array
    {
        return [
            'sucesso'     => $sucesso,
            'xml_envio'   => $xmlEnvio,
            'xml_retorno' => $xmlRetorno,
            'mensagem'    => $mensagem,
        ];
    }

    private static function consulta(?bool $encontrada, ?string $numero, ?string $chave, ?string $xml, ?string $mensagem): array
    {
        return [
            'sucesso'            => $encontrada === true,
            'encontrada'         => $encontrada,
            'cancelada'          => false,
            'numero_nfse'        => $numero,
            'codigo_verificacao' => $chave,
            'xml_retorno'        => $xml ?? '',
            'mensagem'           => $mensagem,
        ];
    }
}
