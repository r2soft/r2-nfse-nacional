<?php

namespace R2soft\NfseNacional;

/**
 * DPS (sem assinatura) a partir do $dadosRps do consumer, no leiaute 1.01 ou 1.02.
 * Conteúdo e ordem dos campos seguem a NFS-e 3850 de Jaraguá/GO, aceita pela Sefin em 2026.
 * Dois regimes: Simples Nacional ME/EPP (1), sem retenção e com o grupo IBSCBS só quando os códigos
 * vierem, e não optante (2), com o grupo obrigatório e retenções opcionais. MEI não foi validado e é recusado.
 *
 * $leiauteRtc = esquema da NT 009, já ativo na produção restrita em 11/2026: finNFSe e indDest sobem
 * para infDPS, cNBS vem antes de xDescServ e o grupo IBSCBS muda de forma. No 1.01 ele só é usado no reenvio
 * em que a Sefin pede o finNFSe.
 *
 * Leiaute 1.02 (NT 009, Release 3: produção restrita em 07/12/2026 e produção em 08/12/2026) = versao="1.02"
 * com a forma da NT 009. finNFSe e indDest vão sempre em infDPS, com ou sem IBS/CBS. Segue o XSD oficial de
 * 08/12/2026 onde ele diverge da NT: regApIBSCBSSN e cAtvSN (item 2.4) ficam fora até a Release 4 (24/12/2026),
 * porque o esquema ainda não os aceita.
 */
final class Dps
{
    public const NS = 'http://www.sped.fazenda.gov.br/nfse';
    /** Leiaute padrão de quem chama Dps::xml sem informar o leiaute (compatibilidade com a 1.5). */
    public const VERSAO = '1.01';
    public const LEIAUTE_101 = '1.01';
    public const LEIAUTE_102 = '1.02';
    public const LEIAUTES = [self::LEIAUTE_101, self::LEIAUTE_102];
    public const VER_APLIC = 'R2-NFSE-NAC-1.0';
    public const SERIE_PADRAO = '2';

    /** cIndOp de operação com imóvel: o grupo imovel é obrigatório (E0932). */
    private const IND_OP_IMOVEL = ['020101', '020201', '020202', '020301', '020401'];
    /** Subitens em que tpOper é obrigatório; nos outros é proibido (E0903 e E0904). */
    private const SUBITENS_TP_OPER = ['1005', '1712'];

    public static function validarLeiaute(string $leiaute): void
    {
        if (!in_array($leiaute, self::LEIAUTES, true)) {
            throw new NfseNacionalException("Leiaute da DPS \"{$leiaute}\" não suportado: use 1.01 ou 1.02.");
        }
    }

    /** "DPS" + cLocEmi(7) + tipo de inscrição (1 CPF, 2 CNPJ) + inscrição(14) + série(5) + nDPS(15). */
    public static function id(string $codigoMunicipio, string $tipo, string $cpfCnpj, string $serie, string $numero): string
    {
        return 'DPS' . self::digitos($codigoMunicipio)
            . (strtoupper($tipo) === 'CPF' ? '1' : '2')
            . str_pad(self::documento($cpfCnpj), 14, '0', STR_PAD_LEFT)
            . str_pad(self::digitos($serie), 5, '0', STR_PAD_LEFT)
            . str_pad(ltrim(self::digitos($numero), '0'), 15, '0', STR_PAD_LEFT);
    }

    public static function xml(array $d, string $ambiente, \DateTimeImmutable $agora, bool $leiauteRtc = false, string $leiaute = self::LEIAUTE_101): string
    {
        self::validarLeiaute($leiaute);
        $v102       = $leiaute === self::LEIAUTE_102;
        $leiauteRtc = $leiauteRtc || $v102;
        $optante = (int) ($d['optante_simples_nacional'] ?? 0);
        if (!in_array($optante, [1, 2], true)) {
            throw new NfseNacionalException('Padrão nacional só suportado para Simples Nacional ME/EPP (1) ou não optante (2).');
        }
        $simples = $optante === 1;
        $serie     = self::digitos((string) ($d['serie'] ?? '')) ?: self::SERIE_PADRAO;
        $numero    = ltrim(self::digitos((string) ($d['numero_rps'] ?? '')), '0');
        $municipio = self::digitos((string) ($d['codigo_municipio'] ?? ''));
        $tipoPrest = strtoupper((string) ($d['prestador_tipo'] ?? 'CNPJ')) === 'CPF' ? 'CPF' : 'CNPJ';
        $docPrest  = self::documento((string) ($d['prestador_cpf_cnpj'] ?? ''));
        $cTribNac  = self::digitos((string) ($d['item_lista_servico'] ?? ''));
        $valor     = round((float) ($d['valor_servicos'] ?? 0), 2);

        if ($numero === '' || strlen($municipio) !== 7 || $docPrest === '') {
            throw new NfseNacionalException('DPS sem número do RPS, código IBGE do município (7 dígitos) ou documento do prestador.');
        }
        if (strlen($cTribNac) !== 6) {
            throw new NfseNacionalException("Item da lista de serviço \"{$d['item_lista_servico']}\" não vira código de tributação nacional de 6 dígitos (ex.: 01.07.01).");
        }
        if ($valor <= 0) {
            throw new NfseNacionalException('Valor do serviço precisa ser maior que zero.');
        }
        $issRetido = self::issRetido($d['iss_retido'] ?? null);
        $irrf      = self::valorRetido($d, 'valor_irrf');
        $csll      = self::valorRetido($d, 'valor_csll');
        self::validarRetencoes($d, $simples, $issRetido, $irrf, $csll, $valor);
        $comIbsCbs = !$simples || self::temIbsCbs($d);
        if ($comIbsCbs) {
            self::validarIbsCbs($d, $cTribNac);
        }
        // regApIBSCBSSN e cAtvSN só existem no leiaute da NT 009 e andam juntos; o XSD 1.02 ainda não os tem (Release 4).
        $atividadeSn = $simples && $comIbsCbs && $leiauteRtc && !$v102 ? self::atividadeSn($d) : '';

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $dps = $doc->appendChild($doc->createElementNS(self::NS, 'DPS'));
        $dps->setAttribute('versao', $leiaute);
        $inf = self::el($dps, 'infDPS');
        $inf->setAttribute('Id', self::id($municipio, $tipoPrest, $docPrest, $serie, $numero));

        self::el($inf, 'tpAmb', $ambiente === 'prod' ? '1' : '2');
        self::el($inf, 'dhEmi', $agora->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->modify('-60 seconds')->format('Y-m-d\TH:i:sP'));
        self::el($inf, 'verAplic', self::VER_APLIC);
        self::el($inf, 'serie', $serie);
        self::el($inf, 'nDPS', $numero);
        self::el($inf, 'dCompet', substr((string) ($d['competencia'] ?? ''), 0, 10));
        self::el($inf, 'tpEmit', '1');
        if ($leiauteRtc) {
            self::el($inf, 'finNFSe', '0');
        }
        self::el($inf, 'cLocEmi', $municipio);

        $prest = self::el($inf, 'prest');
        self::el($prest, $tipoPrest, $docPrest);
        if (trim((string) ($d['prestador_im'] ?? '')) !== '') {
            self::el($prest, 'IM', trim((string) $d['prestador_im']));
        }
        $reg = self::el($prest, 'regTrib');
        self::el($reg, 'opSimpNac', $simples ? '3' : '1');
        if ($simples) {
            self::el($reg, 'regApTribSN', '1');
        }
        if ($atividadeSn !== '') {
            self::el($reg, 'regApIBSCBSSN', (string) $d['ibscbs_regime_sn']);
        }
        self::el($reg, 'regEspTrib', '0');

        $docToma = self::documento((string) ($d['tomador_cpf_cnpj'] ?? ''));
        if ($docToma !== '') {
            $toma = self::el($inf, 'toma');
            self::el($toma, strlen($docToma) === 11 ? 'CPF' : 'CNPJ', $docToma);
            self::el($toma, 'xNome', self::texto($d['tomador_razao_social'] ?? '', 300) ?: 'NAO INFORMADO');
            $cMun = self::digitos((string) ($d['tomador_cod_municipio'] ?? ''));
            $cep  = self::digitos((string) ($d['tomador_cep'] ?? ''));
            if (strlen($cMun) === 7 && strlen($cep) === 8) {
                $end    = self::el($toma, 'end');
                $endNac = self::el($end, 'endNac');
                self::el($endNac, 'cMun', $cMun);
                self::el($endNac, 'CEP', $cep);
                self::el($end, 'xLgr', self::endereco($d['tomador_endereco'] ?? '', 255) ?: 'NAO INFORMADO');
                self::el($end, 'nro', self::endereco($d['tomador_numero'] ?? '', 60) ?: 'S/N');
                $cpl = self::endereco($d['tomador_complemento'] ?? '', 156);
                if ($cpl !== '') {
                    self::el($end, 'xCpl', $cpl);
                }
                self::el($end, 'xBairro', self::endereco($d['tomador_bairro'] ?? '', 60) ?: 'NAO INFORMADO');
            }
        }

        if (($comIbsCbs && $leiauteRtc) || $v102) {
            self::el($inf, 'indDest', '0');
        }

        $serv = self::el($inf, 'serv');
        self::el(self::el($serv, 'locPrest'), 'cLocPrestacao', $municipio);
        $cServ = self::el($serv, 'cServ');
        self::el($cServ, 'cTribNac', $cTribNac);
        $nbs = self::digitos((string) ($d['numero_nbs'] ?? ''));
        if ($comIbsCbs && $leiauteRtc) {
            self::el($cServ, 'cNBS', $nbs);
        }
        if ($atividadeSn !== '') {
            self::el($cServ, 'cAtvSN', $atividadeSn);
        }
        self::el($cServ, 'xDescServ', self::texto($d['discriminacao'] ?? '', 2000) ?: 'Prestação de serviços');
        if ($nbs !== '' && !$leiauteRtc) {
            self::el($cServ, 'cNBS', $nbs);
        }
        $infoCompl = self::texto($d['informacoes_complementares'] ?? '', 2000);
        if ($infoCompl !== '') {
            self::el(self::el($serv, 'infoCompl'), 'xInfComp', $infoCompl);
        }

        $valores = self::el($inf, 'valores');
        self::el(self::el($valores, 'vServPrest'), 'vServ', number_format($valor, 2, '.', ''));
        $trib = self::el($valores, 'trib');
        $mun  = self::el($trib, 'tribMun');
        self::el($mun, 'tribISSQN', '1');
        self::el($mun, 'tpRetISSQN', $issRetido ? '2' : '1');
        $fed = self::el($trib, 'tribFed');
        $pc  = self::el($fed, 'piscofins');
        self::el($pc, 'CST', '00');
        self::el($pc, 'tpRetPisCofins', $csll > 0 ? '8' : '0');
        if ($irrf > 0) {
            self::el($fed, 'vRetIRRF', number_format($irrf, 2, '.', ''));
        }
        if ($csll > 0) {
            self::el($fed, 'vRetCSLL', number_format($csll, 2, '.', ''));
        }
        self::totTrib($trib, $d);

        if ($comIbsCbs) {
            self::ibsCbs($inf, $d, $leiauteRtc);
        }

        return $doc->saveXML($doc->documentElement);
    }

    /**
     * Grupo totTrib (Lei 12.741/2012). Sem tot_trib (ou com null, '' ou []) escreve o vTotTrib zerado de sempre;
     * com tot_trib, UM dos formatos do xs:choice do esquema: valores em R$, percentuais,
     * percentual do Simples ou indTotTrib=0 para não informar nada.
     */
    private static function totTrib(\DOMElement $trib, array $d): void
    {
        $config = $d['tot_trib'] ?? null;
        if ($config === null || $config === '' || $config === []) {
            $tot = self::el(self::el($trib, 'totTrib'), 'vTotTrib');
            self::el($tot, 'vTotTribFed', '0.00');
            self::el($tot, 'vTotTribEst', '0.00');
            self::el($tot, 'vTotTribMun', '0.00');
            return;
        }
        if (!is_array($config)) {
            throw new NfseNacionalException("tot_trib precisa ser um array ('modo', 'fed', 'est', 'mun' ou 'sn').");
        }
        $modo = (string) ($config['modo'] ?? '');
        if ($modo === 'valor' || $modo === 'percentual') {
            $monetario = $modo === 'valor';
            $pai       = self::el(self::el($trib, 'totTrib'), $monetario ? 'vTotTrib' : 'pTotTrib');
            foreach (['fed' => 'Fed', 'est' => 'Est', 'mun' => 'Mun'] as $campo => $sufixo) {
                self::el($pai, ($monetario ? 'vTotTrib' : 'pTotTrib') . $sufixo, self::numeroTrib($config, $campo, $monetario ? null : 100.0, false));
            }
            return;
        }
        if ($modo === 'simples') {
            self::el(self::el($trib, 'totTrib'), 'pTotTribSN', self::numeroTrib($config, 'sn', 99.99, true));
            return;
        }
        if ($modo === 'nao_informar') {
            self::el(self::el($trib, 'totTrib'), 'indTotTrib', '0');
            return;
        }
        throw new NfseNacionalException("tot_trib.modo inválido: use 'valor', 'percentual', 'simples' ou 'nao_informar'.");
    }

    /** Valor de um campo de tot_trib: número não negativo (e até $max) com 2 decimais; $obrigatorio recusa ausente. */
    private static function numeroTrib(array $config, string $campo, ?float $max, bool $obrigatorio): string
    {
        $valor = $config[$campo] ?? ($obrigatorio ? null : 0);
        if (!is_numeric($valor)) {
            throw new NfseNacionalException("tot_trib.{$campo} precisa ser um número.");
        }
        $numero = (float) $valor;
        if ($numero < 0) {
            throw new NfseNacionalException("tot_trib.{$campo} não pode ser negativo.");
        }
        if ($max !== null && $numero > $max) {
            throw new NfseNacionalException('tot_trib.' . $campo . ' precisa estar entre 0 e ' . number_format($max, 2, '.', '') . '.');
        }
        return number_format($numero, 2, '.', '');
    }

    /** Aceita bool, 't'/'f' do Postgres e 1 = sim / 2 = não do Megasoft e de nucleo.nfses. */
    private static function issRetido($valor): bool
    {
        $v = strtolower(trim(is_bool($valor) ? (string) (int) $valor : (string) $valor));
        if (in_array($v, ['1', 't', 'true'], true)) {
            return true;
        }
        if (in_array($v, ['', '0', '2', 'f', 'false'], true)) {
            return false;
        }
        throw new NfseNacionalException("Valor de iss_retido desconhecido: \"{$v}\". Use true ou false.");
    }

    private static function valorRetido(array $d, string $campo): float
    {
        $valor = $d[$campo] ?? 0;
        if ($valor === '') {
            return 0.0;
        }
        if (!is_numeric($valor) || (float) $valor < 0) {
            throw new NfseNacionalException("{$campo} precisa ser um número maior ou igual a zero, com ponto decimal.");
        }
        return round((float) $valor, 2);
    }

    private static function validarRetencoes(array $d, bool $simples, bool $issRetido, float $irrf, float $csll, float $valor): void
    {
        if (!$issRetido && $irrf <= 0 && $csll <= 0) {
            return;
        }
        if ($simples) {
            throw new NfseNacionalException('Retenção de ISS, IR ou CSLL só é suportada para empresa fora do Simples.');
        }
        if ($irrf >= $valor || $csll >= $valor) {
            throw new NfseNacionalException('Valor retido de IR ou CSLL precisa ser menor que o valor do serviço.');
        }
        if (round($irrf + $csll, 2) > $valor) {
            throw new NfseNacionalException('IR e CSLL retidos, somados, não podem passar do valor do serviço.');
        }
        if ($issRetido && (
            !in_array(strlen(self::documento((string) ($d['tomador_cpf_cnpj'] ?? ''))), [11, 14], true)
            || strlen(self::digitos((string) ($d['tomador_cod_municipio'] ?? ''))) !== 7
            || strlen(self::digitos((string) ($d['tomador_cep'] ?? ''))) !== 8
        )) {
            throw new NfseNacionalException('ISS retido exige CPF/CNPJ e endereço do tomador, com CEP e código IBGE.');
        }
    }

    /** No Simples, qualquer um dos três códigos liga o grupo; faltando outro, validarIbsCbs recusa. */
    private static function temIbsCbs(array $d): bool
    {
        return trim(($d['ibscbs_cst'] ?? '') . ($d['ibscbs_cclasstrib'] ?? '') . ($d['ibscbs_cindop'] ?? '')) !== '';
    }

    /** cAtvSN, ou '' quando não configurado. Valida junto o regime, que vai no mesmo leiaute. */
    private static function atividadeSn(array $d): string
    {
        $atividade = trim((string) ($d['ibscbs_cativsn'] ?? ''));
        if ($atividade === '') {
            return '';
        }
        if (!preg_match('/^\d{2}$/', $atividade)) {
            throw new NfseNacionalException('Atividade do Simples (ibscbs_cativsn) precisa de 2 dígitos, ex.: 09.');
        }
        if (!in_array((string) ($d['ibscbs_regime_sn'] ?? ''), ['1', '2', '3'], true)) {
            throw new NfseNacionalException('Regime do IBS/CBS no Simples (ibscbs_regime_sn) precisa ser 1, 2 ou 3.');
        }
        return $atividade;
    }

    private static function validarIbsCbs(array $d, string $cTribNac): void
    {
        if (strlen(self::digitos((string) ($d['numero_nbs'] ?? ''))) !== 9) {
            throw new NfseNacionalException('Nota com IBS/CBS precisa do código NBS com 9 dígitos na configuração da NFS-e.');
        }
        $tamanhos = ['ibscbs_cst' => 3, 'ibscbs_cclasstrib' => 6, 'ibscbs_cindop' => 6];
        foreach ($tamanhos as $campo => $tamanho) {
            if (strlen(self::digitos((string) ($d[$campo] ?? ''))) !== $tamanho) {
                throw new NfseNacionalException("Nota com IBS/CBS precisa do campo {$campo} com {$tamanho} dígitos na configuração da NFS-e.");
            }
        }
        if (substr(self::digitos((string) $d['ibscbs_cclasstrib']), 0, 3) !== self::digitos((string) $d['ibscbs_cst'])) {
            throw new NfseNacionalException('O cClassTrib do IBS/CBS precisa começar pelo CST (E0959).');
        }
        $tpOper = (string) ($d['ibscbs_tpoper'] ?? '');
        if (in_array(substr($cTribNac, 0, 4), self::SUBITENS_TP_OPER, true)) {
            if (!in_array($tpOper, ['1', '4', '5'], true)) {
                throw new NfseNacionalException('Intermediação ou administração de imóvel exige o tipo de operação (ibscbs_tpoper) 1, 4 ou 5. Os tipos 2 e 3 exigem nota referenciada e não são suportados.');
            }
        } elseif ($tpOper !== '') {
            throw new NfseNacionalException('Tipo de operação (ibscbs_tpoper) só é aceito nos subitens 10.05 e 17.12.');
        }
        if (self::exigeImovel($d)) {
            $im = (array) ($d['imovel'] ?? []);
            if (strlen(self::digitos((string) ($im['cod_municipio'] ?? ''))) !== 7
                || strlen(self::digitos((string) ($im['cep'] ?? ''))) !== 8
                || self::endereco($im['logradouro'] ?? '', 255) === ''
                || self::endereco($im['bairro'] ?? '', 60) === ''
            ) {
                throw new NfseNacionalException('A nota desta operação exige o endereço do imóvel: código IBGE, CEP, logradouro e bairro.');
            }
        }
    }

    private static function exigeImovel(array $d): bool
    {
        return in_array(self::digitos((string) ($d['ibscbs_cindop'] ?? '')), self::IND_OP_IMOVEL, true);
    }

    /** Grupo IBSCBS: no leiaute atual finNFSe e indDest ficam aqui dentro; no da NT 009 ficam em infDPS. */
    private static function ibsCbs(\DOMElement $inf, array $d, bool $leiauteRtc): void
    {
        $g = self::el($inf, 'IBSCBS');
        if (!$leiauteRtc) {
            self::el($g, 'finNFSe', '0');
        }
        self::el($g, 'cIndOp', self::digitos((string) $d['ibscbs_cindop']));
        if ((string) ($d['ibscbs_tpoper'] ?? '') !== '') {
            self::el($g, 'tpOper', (string) $d['ibscbs_tpoper']);
        }
        if (!$leiauteRtc) {
            self::el($g, 'indDest', '0');
        }
        if (self::exigeImovel($d)) {
            $im     = (array) $d['imovel'];
            $imovel = self::el($g, 'imovel');
            if ($leiauteRtc) {
                self::el($imovel, 'cMun', self::digitos((string) $im['cod_municipio']));
                $imovel = self::el($imovel, 'gUnidImob');
            }
            $inscricao = self::texto($im['inscricao'] ?? '', 30);
            if ($inscricao !== '') {
                self::el($imovel, 'inscImobFisc', $inscricao);
            }
            $end = self::el($imovel, 'end');
            self::el($end, 'CEP', self::digitos((string) $im['cep']));
            self::el($end, 'xLgr', self::endereco($im['logradouro'], 255));
            self::el($end, 'nro', self::endereco($im['numero'] ?? '', 60) ?: 'S/N');
            $cpl = self::endereco($im['complemento'] ?? '', 156);
            if ($cpl !== '') {
                self::el($end, 'xCpl', $cpl);
            }
            self::el($end, 'xBairro', self::endereco($im['bairro'], 60));
        }
        $trib = self::el(self::el($g, 'valores'), 'trib');
        if (!$leiauteRtc) {
            $trib = self::el($trib, 'gIBSCBS');
        }
        self::el($trib, 'CST', self::digitos((string) $d['ibscbs_cst']));
        self::el($trib, 'cClassTrib', self::digitos((string) $d['ibscbs_cclasstrib']));
    }

    private static function el(\DOMNode $pai, string $nome, ?string $valor = null): \DOMElement
    {
        $doc = $pai instanceof \DOMDocument ? $pai : $pai->ownerDocument;
        $no  = $doc->createElementNS(self::NS, $nome);
        if ($valor !== null) {
            $no->appendChild($doc->createTextNode($valor));
        }
        $pai->appendChild($no);
        return $no;
    }

    /** UTF-8, sem caracteres de controle, espaços colapsados, cortado em $max. */
    private static function texto($valor, int $max): string
    {
        $s = (string) $valor;
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
        }
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
        $s = trim(preg_replace('/\s+/u', ' ', $s));
        return rtrim(mb_substr($s, 0, $max));
    }

    /** Texto de endereço: o TSString do esquema só aceita até "ÿ" (U+00FF) e recusa travessão e aspas curvas. */
    private static function endereco($valor, int $max): string
    {
        $s = strtr(self::texto($valor, PHP_INT_MAX), [
            '–' => '-', '—' => '-', '‘' => "'", '’' => "'", '“' => '"', '”' => '"', '…' => '...',
        ]);
        return self::texto(preg_replace('/[^\x{20}-\x{FF}]/u', '', $s), $max);
    }

    private static function digitos(string $valor): string
    {
        return preg_replace('/\D/', '', $valor);
    }

    /** CPF/CNPJ sem máscara; mantém letras do CNPJ alfanumérico. */
    private static function documento(string $valor): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($valor));
    }
}
