<?php

namespace R2soft\NfseNacional\Tests\Regressao;

use R2soft\NfseNacional\Danfse\DanfseDados;
use R2soft\NfseNacional\Dps;
use R2soft\NfseNacional\NfseNacionalService;
use R2soft\NfseNacional\PedidoCancelamento;
use R2soft\NfseNacional\SefinClient;
use R2soft\NfseNacional\SefinSemResposta;
use R2soft\NfseNacional\Tests\CertificadoDeTeste;
use R2soft\NfseNacional\Tests\DpsNaoOptanteTest;
use R2soft\NfseNacional\Tests\DpsTest;

/** Sefin gravada: devolve as respostas na ordem e anota cada requisição. */
class SefinGravada extends SefinClient
{
    /** @var array */
    public $respostas;
    /** @var array */
    public $chamadas = [];

    public function __construct(array $respostas)
    {
        parent::__construct('hom', '', '');
        $this->respostas = $respostas;
    }

    protected function requisitar(string $metodo, string $caminho, ?string $corpo = null): array
    {
        $this->chamadas[] = [$metodo, $caminho, SaidaDoPacote::corpoLegivel($corpo)];
        $r = array_shift($this->respostas);
        if ($r instanceof \Throwable) {
            throw $r;
        }
        return $r;
    }
}

/**
 * Tudo o que o pacote entrega a quem já o usa, com a config de hoje (sem 'leiaute' nem 'reenvio_leiaute_1_02'):
 * o XML da DPS e do cancelamento, os retornos e as requisições de emitir, consultar, cancelar,
 * situacaoCancelamento e xmlNfse, os dados do DANFSe e as exceções. A assinatura XML sai da comparação
 * (o certificado de teste é gerado a cada execução); o resto é comparado byte a byte.
 *
 * tests/Regressao/gerar-saida.php roda esta classe contra o src/ da v1.5.0 e grava
 * tests/fixtures/regressao/saida-v1.5.0.json. O RegressaoV150Test compara com o src/ atual.
 */
class SaidaDoPacote
{
    private const CHAVE = '52118002211222333000181000000000064526110000000001';
    private const AGORA = '2027-01-05T12:00:00-03:00';

    public static function semAssinatura(string $xml): string
    {
        return (string) preg_replace('#<Signature\b.*</Signature>#s', '<Signature/>', $xml);
    }

    public static function corpoLegivel(?string $corpo): ?string
    {
        if ($corpo === null) {
            return null;
        }
        $json = json_decode($corpo, true);
        if (!is_array($json)) {
            return $corpo;
        }
        foreach ($json as $campo => $valor) {
            if (is_string($valor) && substr((string) $campo, -7) === 'GZipB64') {
                $json[$campo] = self::semAssinatura((string) gzdecode((string) base64_decode($valor)));
            }
        }
        return (string) json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, array> */
    public static function cenarios(): array
    {
        $simples = DpsTest::dados(['competencia' => '2027-01-01']);
        $ibsCbs  = ['ibscbs_cst' => '000', 'ibscbs_cclasstrib' => '000001', 'ibscbs_cindop' => '050101'];

        return [
            'simples_sem_ibscbs'   => $simples,
            'simples_com_ibscbs'   => array_merge($simples, $ibsCbs),
            'simples_atividade_sn' => array_merge($simples, $ibsCbs, ['ibscbs_cativsn' => '09', 'ibscbs_regime_sn' => '1']),
            'nao_optante_imovel'   => DpsNaoOptanteTest::dados(),
        ];
    }

    private static function nfseGzip(string $numero): string
    {
        return base64_encode((string) gzencode('<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01"><infNFSe Id="NFS' . self::CHAVE . '"><nNFSe>' . $numero . '</nNFSe></infNFSe></NFSe>'));
    }

    private static function eventoGzip(): string
    {
        return base64_encode((string) gzencode('<pedRegEvento xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01"><infPedReg Id="PRE' . self::CHAVE . '101101"><chNFSe>' . self::CHAVE . '</chNFSe></infPedReg></pedRegEvento>'));
    }

    /** Respostas da Sefin para cada fluxo de emissão. */
    private static function respostasEmissao(): array
    {
        $erro = static function (string $codigo, string $descricao, string $complemento = ''): array {
            return [400, ['erros' => [array_filter(['Codigo' => $codigo, 'Descricao' => $descricao, 'Complemento' => $complemento])]]];
        };
        return [
            'aceita'              => [[201, ['chaveAcesso' => self::CHAVE, 'nfseXmlGZipB64' => self::nfseGzip('3901')]]],
            'aceita_busca_xml'    => [[201, ['chaveAcesso' => self::CHAVE]], [200, ['chaveAcesso' => self::CHAVE, 'nfseXmlGZipB64' => self::nfseGzip('3902')]]],
            'recusa_e0188'        => [$erro('E0188', 'CNPJ do tomador informado na DPS é inválido.')],
            'recusa_erro_unico'   => [[400, ['erro' => ['codigo' => 'E0188', 'descricao' => 'CNPJ do tomador informado na DPS é inválido.']]]],
            'e1235_pede_finnfse'  => [
                $erro('E1235', 'Falha no esquema XML do DF-e.', "The element 'infDPS' has invalid child element 'cLocEmi'. List of possible elements expected: 'cMotivoEmisTI, finNFSe'."),
                [201, ['chaveAcesso' => self::CHAVE, 'nfseXmlGZipB64' => self::nfseGzip('3903')]],
            ],
            'e1235_versao'        => [$erro('E1235', 'Falha no esquema XML do DF-e.', "The 'versao' attribute is invalid - The value '1.01' is invalid according to its datatype 'http://www.sped.fazenda.gov.br/nfse:TVerNFSe' - The Pattern constraint failed.")],
            'e1235_outro'         => [$erro('E1235', 'Falha no esquema XML do DF-e.', 'xNome inválido')],
            'certificado_recusado' => [[403, null]],
            'http_502'            => [[502, null]],
            'timeout'             => [new SefinSemResposta('timeout')],
        ];
    }

    /** @return array<string, mixed> */
    public static function gerar(): array
    {
        $agora = new \DateTimeImmutable(self::AGORA);
        $pfx   = CertificadoDeTeste::pfx('s');
        $saida = [];

        foreach (self::cenarios() as $nome => $dados) {
            foreach (['hom', 'prod'] as $ambiente) {
                $saida["dps/{$nome}/{$ambiente}"]     = Dps::xml($dados, $ambiente, $agora);
                $saida["dps_rtc/{$nome}/{$ambiente}"] = Dps::xml($dados, $ambiente, $agora, true);
            }
        }
        foreach (['hom', 'prod'] as $ambiente) {
            $saida["cancelamento/{$ambiente}"] = PedidoCancelamento::xml(self::CHAVE, '11222333000181', 1, 'Nota emitida com dados incorretos', $ambiente, $agora);
        }

        foreach (['hom', 'prod'] as $ambiente) {
            $config = ['ambiente' => $ambiente, 'certificado_conteudo' => $pfx, 'certificado_senha' => 's'];

            foreach (self::cenarios() as $nome => $dados) {
                foreach (self::respostasEmissao() as $fluxo => $respostas) {
                    $saida["emitir/{$ambiente}/{$nome}/{$fluxo}"] = self::chamar($respostas, static function (NfseNacionalService $s) use ($config, $dados) {
                        return $s->emitir($config, $dados);
                    });
                }
            }

            $consulta = ['numero_rps' => '645', 'serie' => '2', 'codigo_municipio' => '5211800', 'prestador_cpf_cnpj' => '11222333000181', 'prestador_tipo' => 'CNPJ'];
            foreach ([
                'achada'      => [[200, ['chaveAcesso' => self::CHAVE]], [200, ['chaveAcesso' => self::CHAVE, 'nfseXmlGZipB64' => self::nfseGzip('3904')]]],
                'nao_achada'  => [[404, null]],
                'sem_resposta' => [new SefinSemResposta('timeout')],
            ] as $fluxo => $respostas) {
                $saida["consultar/{$ambiente}/{$fluxo}"] = self::chamar($respostas, static function (NfseNacionalService $s) use ($config, $consulta) {
                    return $s->consultar($config, $consulta);
                });
            }

            $cancelamento = ['chave' => self::CHAVE, 'prestador_cpf_cnpj' => '11222333000181', 'motivo_codigo' => 1, 'motivo_texto' => 'Nota emitida com dados incorretos'];
            foreach ([
                'aceito'       => [[201, ['eventoXmlGZipB64' => self::eventoGzip()]]],
                'recusado'     => [[400, ['erros' => [['Codigo' => 'E0840', 'Descricao' => 'NFS-e já cancelada.']]]]],
                'sem_erros'    => [[403, null]],
                'sem_resposta' => [[502, null]],
            ] as $fluxo => $respostas) {
                $saida["cancelar/{$ambiente}/{$fluxo}"] = self::chamar($respostas, static function (NfseNacionalService $s) use ($config, $cancelamento) {
                    return $s->cancelar($config, $cancelamento);
                });
            }

            foreach ([
                'nao_cancelada' => [[404, null], [404, null], [404, null]],
                'cancelada'     => [[200, ['eventoXmlGZipB64' => self::eventoGzip()]]],
                'inconclusivo'  => [new SefinSemResposta('timeout')],
            ] as $fluxo => $respostas) {
                $saida["situacaoCancelamento/{$ambiente}/{$fluxo}"] = self::chamar($respostas, static function (NfseNacionalService $s) use ($config) {
                    return $s->situacaoCancelamento($config, self::CHAVE);
                });
            }

            foreach ([
                'achada'     => [[200, ['chaveAcesso' => self::CHAVE, 'nfseXmlGZipB64' => self::nfseGzip('3905')]]],
                'nao_achada' => [[404, null]],
            ] as $fluxo => $respostas) {
                $saida["xmlNfse/{$ambiente}/{$fluxo}"] = self::chamar($respostas, static function (NfseNacionalService $s) use ($config) {
                    return $s->xmlNfse($config, self::CHAVE);
                });
            }
        }

        $saida['excecao/mei'] = self::excecao(static function () use ($agora) {
            Dps::xml(DpsTest::dados(['optante_simples_nacional' => '3']), 'hom', $agora);
        });
        $saida['excecao/sem_certificado'] = self::excecao(static function () {
            (new NfseNacionalService())->emitir(['ambiente' => 'hom'], DpsTest::dados());
        });

        foreach (glob(__DIR__ . '/../fixtures/danfse/*.xml') ?: [] as $arquivo) {
            $saida['danfse/' . basename($arquivo)] = DanfseDados::doXml((string) file_get_contents($arquivo));
        }

        return $saida;
    }

    private static function chamar(array $respostas, callable $acao): array
    {
        $sefin   = new SefinGravada($respostas);
        $servico = new NfseNacionalService(
            static function () use ($sefin) {
                return $sefin;
            },
            static function () {
                return new \DateTimeImmutable(self::AGORA);
            }
        );
        try {
            $retorno = $acao($servico);
        } catch (\Throwable $e) {
            $retorno = ['excecao' => get_class($e), 'mensagem' => $e->getMessage()];
        }
        if (is_array($retorno)) {
            foreach ($retorno as $campo => $valor) {
                if (is_string($valor)) {
                    $retorno[$campo] = self::semAssinatura($valor);
                }
            }
        }
        return ['retorno' => $retorno, 'requisicoes' => $sefin->chamadas];
    }

    private static function excecao(callable $acao): array
    {
        try {
            $acao();
            return ['excecao' => null];
        } catch (\Throwable $e) {
            return ['excecao' => get_class($e), 'mensagem' => $e->getMessage()];
        }
    }

    /**
     * API pública: classes, constantes e métodos públicos com os parâmetros.
     * @return array<string, mixed>
     */
    public static function api(string $src): array
    {
        $api = [];
        $it  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        $arquivos = [];
        foreach ($it as $arquivo) {
            if (substr((string) $arquivo, -4) === '.php') {
                $arquivos[] = substr((string) $arquivo, strlen(rtrim($src, '/')) + 1, -4);
            }
        }
        sort($arquivos);
        foreach ($arquivos as $relativo) {
            $classe = 'R2soft\\NfseNacional\\' . str_replace('/', '\\', $relativo);
            $r      = new \ReflectionClass($classe);
            $metodos = [];
            foreach ($r->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->getDeclaringClass()->getName() !== $classe) {
                    continue;
                }
                $params = [];
                foreach ($m->getParameters() as $p) {
                    $params[] = [
                        'nome'     => $p->getName(),
                        'tipo'     => $p->hasType() ? (string) $p->getType() : null,
                        'opcional' => $p->isOptional(),
                        'padrao'   => $p->isDefaultValueAvailable() ? var_export($p->getDefaultValue(), true) : null,
                    ];
                }
                $metodos[$m->getName()] = [
                    'estatico' => $m->isStatic(),
                    'retorno'  => $m->hasReturnType() ? (string) $m->getReturnType() : null,
                    'params'   => $params,
                ];
            }
            ksort($metodos);
            $constantes = [];
            foreach ($r->getReflectionConstants() as $c) {
                if ($c->isPublic() && $c->getDeclaringClass()->getName() === $classe) {
                    $constantes[$c->getName()] = $c->getValue();
                }
            }
            ksort($constantes);
            $api[$classe] = ['constantes' => $constantes, 'metodos' => $metodos];
        }
        return $api;
    }
}
