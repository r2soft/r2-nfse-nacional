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
    /** Locação, cessão onerosa e arrendamento de imóvel (NT 009, 2.6): só estes cTribNac levam o grupo gLocacao. */
    private const SUBITEM_LOCACAO = '9903';
    private const NBS_LOCACAO_RESIDENCIAL = '110021000';
    private const NBS_LOCACAO_NAO_RESIDENCIAL = '110022000';
    /** tpAjusteBCLocImoveis => NBS em que o ajuste é aceito ([] = qualquer NBS). */
    private const AJUSTES_LOCACAO = [
        '01' => [self::NBS_LOCACAO_RESIDENCIAL, self::NBS_LOCACAO_NAO_RESIDENCIAL],
        '02' => [self::NBS_LOCACAO_RESIDENCIAL, self::NBS_LOCACAO_NAO_RESIDENCIAL],
        '03' => [self::NBS_LOCACAO_RESIDENCIAL, self::NBS_LOCACAO_NAO_RESIDENCIAL],
        '04' => [self::NBS_LOCACAO_RESIDENCIAL],
        '99' => [],
    ];
    /** Limites do XSD 1.02 (a NT 009 fala em 1000 ajustes; vale o esquema). */
    private const MAX_UNIDADES_LOCACAO = 99;
    private const MAX_AJUSTES_UNIDADE = 10;
    /** Teto de vTotOper para o cálculo em centavos inteiros caber em 64 bits. */
    private const MAX_VALOR_LOCACAO = 999999999999.99;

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
        $locacao = self::locacao($d, $leiaute, $cTribNac, $simples);
        if ($locacao !== null) {
            $valor = self::valorServLocacao($d, $locacao);
        }
        if ($valor <= 0) {
            throw new NfseNacionalException('Valor do serviço precisa ser maior que zero.');
        }
        $issRetido = self::issRetido($d['iss_retido'] ?? null);
        $irrf      = self::valorRetido($d, 'valor_irrf');
        $csll      = self::valorRetido($d, 'valor_csll');
        self::validarRetencoes($d, $simples, $issRetido, $irrf, $csll, $valor);
        $tribIssqn = self::tribIssqn($d, $locacao !== null, $issRetido);
        $comIbsCbs = !$simples || self::temIbsCbs($d);
        if ($comIbsCbs) {
            self::validarIbsCbs($d, $cTribNac, $locacao !== null);
        }
        if ($locacao !== null) {
            self::validarAjustesLocacao($locacao, self::digitos((string) ($d['numero_nbs'] ?? '')));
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
        if ($locacao !== null) {
            self::descontosLocacao($valores, $locacao);
        }
        $trib = self::el($valores, 'trib');
        $mun  = self::el($trib, 'tribMun');
        self::el($mun, 'tribISSQN', $tribIssqn);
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
            self::ibsCbs($inf, $d, $leiauteRtc, $locacao);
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

    private static function validarIbsCbs(array $d, string $cTribNac, bool $locacao = false): void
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
        if (self::exigeImovel($d) && !$locacao) {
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
    private static function ibsCbs(\DOMElement $inf, array $d, bool $leiauteRtc, ?array $locacao = null): void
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
        if ($locacao !== null) {
            self::imovelLocacao($g, $locacao);
        } elseif (self::exigeImovel($d)) {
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

    /**
     * Locação, cessão onerosa ou arrendamento de imóvel (NT 009 v1.02, item 2.6), a partir da chave opcional
     * 'locacao'. Sem ela (ou com null, '' ou []) devolve null e a DPS sai como antes. Devolve os dados já
     * validados e normalizados: percentual e valores em centavos inteiros, unidades com endereço ou CIB.
     */
    private static function locacao(array $d, string $leiaute, string $cTribNac, bool $simples): ?array
    {
        $loc = $d['locacao'] ?? null;
        if ($loc === null || $loc === '' || $loc === []) {
            return null;
        }
        if (!is_array($loc)) {
            throw new NfseNacionalException('locacao precisa ser um array.');
        }
        if ($leiaute !== self::LEIAUTE_102) {
            throw new NfseNacionalException('A locação de imóvel (grupo gLocacao) só existe no leiaute 1.02.');
        }
        if (substr($cTribNac, 0, 4) !== self::SUBITEM_LOCACAO) {
            throw new NfseNacionalException('A locação de imóvel só é aceita nos códigos de tributação do subitem 99.03 (ex.: 99.03.01).');
        }
        if ($simples && !self::temIbsCbs($d)) {
            throw new NfseNacionalException('A locação de imóvel exige o grupo IBS/CBS: informe ibscbs_cst, ibscbs_cclasstrib e ibscbs_cindop.');
        }
        if (!self::exigeImovel($d)) {
            throw new NfseNacionalException('A locação de imóvel exige um ibscbs_cindop de operação com imóvel (ex.: 020101).');
        }
        $imovel = $d['imovel'] ?? null;
        if ($imovel !== null && $imovel !== '' && $imovel !== []) {
            throw new NfseNacionalException('Na locação, o imóvel vai em locacao (cod_municipio e unidades), não em imovel.');
        }
        $cMun = self::digitos((string) ($loc['cod_municipio'] ?? ''));
        if (strlen($cMun) !== 7) {
            throw new NfseNacionalException('locacao.cod_municipio precisa do código IBGE do município do imóvel (7 dígitos).');
        }

        $pCop = $loc['percentual_copropriedade'] ?? 100;
        $pCop = $pCop === '' ? 100 : $pCop;
        if (!is_numeric($pCop) || round((float) $pCop, 2) <= 0 || round((float) $pCop, 2) > 100) {
            throw new NfseNacionalException('locacao.percentual_copropriedade precisa ser um número maior que 0 e até 100 (100 = um só locador).');
        }
        $total = self::centavosLocacao($loc, 'valor_total', true);
        if ($total <= 0) {
            throw new NfseNacionalException('locacao.valor_total precisa ser maior que zero.');
        }
        $descIncond = self::centavosLocacao($loc, 'desconto_incondicionado_total', false);
        $descCond   = self::centavosLocacao($loc, 'desconto_condicionado_total', false);
        foreach (['desconto_incondicionado_total' => $descIncond, 'desconto_condicionado_total' => $descCond] as $campo => $desconto) {
            if ($desconto !== null && $desconto > $total) {
                throw new NfseNacionalException("locacao.{$campo} não pode passar de locacao.valor_total.");
            }
        }
        if ((int) $descIncond + (int) $descCond > $total) {
            throw new NfseNacionalException('Os descontos da locação, somados (desconto_incondicionado_total + desconto_condicionado_total), não podem passar de locacao.valor_total.');
        }

        $venc = trim((string) ($loc['vencimento_original'] ?? ''));
        if ($venc !== '') {
            $data = \DateTimeImmutable::createFromFormat('!Y-m-d', $venc);
            if (!$data || $data->format('Y-m-d') !== $venc || substr($venc, 0, 2) !== '20') {
                throw new NfseNacionalException('locacao.vencimento_original precisa ser uma data AAAA-MM-DD válida.');
            }
        }

        $unidades = $loc['unidades'] ?? [];
        if (!is_array($unidades)) {
            throw new NfseNacionalException('locacao.unidades precisa ser uma lista.');
        }
        if (count($unidades) > self::MAX_UNIDADES_LOCACAO) {
            throw new NfseNacionalException('locacao.unidades aceita no máximo ' . self::MAX_UNIDADES_LOCACAO . ' unidades imobiliárias.');
        }
        $normalizadas = [];
        $somaAjustes  = 0;
        foreach (array_values($unidades) as $i => $unidade) {
            $n = $i + 1;
            if (!is_array($unidade)) {
                throw new NfseNacionalException("locacao.unidades[{$n}] precisa ser um array.");
            }
            $u = self::unidadeLocacao($unidade, $n);
            foreach ($u['ajustes'] as $ajuste) {
                $somaAjustes += $ajuste['valor'];
            }
            $normalizadas[] = $u;
        }
        if ($somaAjustes > $total) {
            throw new NfseNacionalException('Os ajustes da base de cálculo (gAjusteBCLocImoveis), somados, não podem passar de locacao.valor_total.');
        }

        return [
            'cod_municipio' => $cMun,
            'pcop'          => (int) round((float) $pCop * 100),
            'total'         => $total,
            'desc_incond'   => $descIncond,
            'desc_cond'     => $descCond,
            'vencimento'    => $venc,
            'unidades'      => $normalizadas,
        ];
    }

    /** Uma gUnidImob: inscrição opcional, CIB ou endereço (xs:choice) e até 10 ajustes. */
    private static function unidadeLocacao(array $u, int $n): array
    {
        $campo = "locacao.unidades[{$n}]";
        $cib   = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($u['cib'] ?? '')));
        $temEndereco = trim((string) ($u['cep'] ?? '') . (string) ($u['logradouro'] ?? '')) !== '';
        $algumCampoDeEndereco = false;
        foreach (['cep', 'logradouro', 'numero', 'complemento', 'bairro'] as $chave) {
            $algumCampoDeEndereco = $algumCampoDeEndereco || trim((string) ($u[$chave] ?? '')) !== '';
        }
        if ($cib !== '' && $algumCampoDeEndereco) {
            throw new NfseNacionalException("{$campo}: informe o CIB ou o endereço do imóvel, não os dois (o esquema aceita um só).");
        }
        if ($cib === '' && !$temEndereco) {
            throw new NfseNacionalException("{$campo}: informe o CIB (8 caracteres) ou o endereço do imóvel (CEP e logradouro).");
        }
        $endereco = null;
        if ($cib !== '') {
            if (strlen($cib) !== 8) {
                throw new NfseNacionalException("{$campo}.cib precisa ter 8 caracteres (Cadastro Imobiliário Brasileiro).");
            }
        } else {
            $endereco = [
                'cep'         => self::digitos((string) ($u['cep'] ?? '')),
                'logradouro'  => self::endereco($u['logradouro'] ?? '', 255),
                'numero'      => self::endereco($u['numero'] ?? '', 60) ?: 'S/N',
                'complemento' => self::endereco($u['complemento'] ?? '', 156),
                'bairro'      => self::endereco($u['bairro'] ?? '', 60),
            ];
            if (strlen($endereco['cep']) !== 8 || $endereco['logradouro'] === '') {
                throw new NfseNacionalException("{$campo}: o endereço do imóvel precisa de CEP (8 dígitos) e logradouro.");
            }
        }

        $ajustes = $u['ajustes'] ?? [];
        if (!is_array($ajustes)) {
            throw new NfseNacionalException("{$campo}.ajustes precisa ser uma lista.");
        }
        if (count($ajustes) > self::MAX_AJUSTES_UNIDADE) {
            throw new NfseNacionalException("{$campo}.ajustes aceita no máximo " . self::MAX_AJUSTES_UNIDADE . ' ajustes por unidade.');
        }
        $normalizados = [];
        foreach (array_values($ajustes) as $j => $ajuste) {
            $c = "{$campo}.ajustes[" . ($j + 1) . ']';
            if (!is_array($ajuste)) {
                throw new NfseNacionalException("{$c} precisa ser um array.");
            }
            $tipo = trim((string) ($ajuste['tipo'] ?? ''));
            $tipo = preg_match('/^\d$/', $tipo) ? '0' . $tipo : $tipo;
            if (!array_key_exists($tipo, self::AJUSTES_LOCACAO)) {
                throw new NfseNacionalException("{$c}.tipo precisa ser 01 (tributos), 02 (emolumentos), 03 (condomínio), 04 (redutor social) ou 99 (outros).");
            }
            $descricao = self::texto($ajuste['descricao'] ?? '', 150);
            if ($descricao !== '' && $tipo !== '99') {
                throw new NfseNacionalException("{$c}.descricao só é aceita no tipo 99 (outras parcelas).");
            }
            if ($descricao === '' && $tipo === '99') {
                throw new NfseNacionalException("{$c}.descricao é obrigatória no tipo 99 (outras parcelas), regra E0944.");
            }
            $valor = self::centavosLocacao($ajuste, 'valor', true, $c);
            if ($valor <= 0) {
                throw new NfseNacionalException("{$c}.valor precisa ser maior que zero.");
            }
            $normalizados[] = ['tipo' => $tipo, 'descricao' => $descricao, 'valor' => $valor];
        }

        return [
            'inscricao' => self::texto($u['inscricao'] ?? '', 30),
            'cib'       => $cib,
            'endereco'  => $endereco,
            'ajustes'   => $normalizados,
        ];
    }

    /** Valor monetário em centavos inteiros; null quando não obrigatório e ausente. */
    private static function centavosLocacao(array $dados, string $chave, bool $obrigatorio, string $prefixo = 'locacao'): ?int
    {
        $valor = $dados[$chave] ?? null;
        if ($valor === null || $valor === '') {
            if ($obrigatorio) {
                throw new NfseNacionalException("{$prefixo}.{$chave} é obrigatório.");
            }
            return null;
        }
        if (!is_numeric($valor) || (float) $valor < 0) {
            throw new NfseNacionalException("{$prefixo}.{$chave} precisa ser um número maior ou igual a zero, com ponto decimal.");
        }
        if ((float) $valor > self::MAX_VALOR_LOCACAO) {
            throw new NfseNacionalException("{$prefixo}.{$chave} passa do limite aceito pelo pacote (R$ 999.999.999.999,99).");
        }
        return (int) round((float) $valor * 100);
    }

    /** pCopropriedade × valor, em centavos, arredondado meio para cima (percentual em centésimos). */
    private static function proporcional(int $pcop, int $centavos): int
    {
        return intdiv($pcop * $centavos + 5000, 10000);
    }

    private static function reais(int $centavos): string
    {
        return intdiv($centavos, 100) . '.' . str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }

    /** vServ = pCopropriedade × vTotOper (NT 009). Se valor_servicos vier, tem de bater com o cálculo. */
    private static function valorServLocacao(array $d, array $loc): float
    {
        $calculado = self::proporcional($loc['pcop'], $loc['total']);
        $informado = $d['valor_servicos'] ?? '';
        if ($informado !== '' && $informado !== null) {
            if (!is_numeric($informado) || (int) round((float) $informado * 100) !== $calculado) {
                throw new NfseNacionalException('valor_servicos (' . $informado . ') diverge de percentual_copropriedade × valor_total da locação (' . self::reais($calculado) . '). Na locação, o valor do serviço sai desse cálculo.');
            }
        }
        return $calculado / 100;
    }

    /** NBS de cada ajuste: 01, 02 e 03 só nas NBS de locação; 04 (redutor social) só na residencial. */
    private static function validarAjustesLocacao(array $loc, string $nbs): void
    {
        foreach ($loc['unidades'] as $u) {
            foreach ($u['ajustes'] as $ajuste) {
                $aceitas = self::AJUSTES_LOCACAO[$ajuste['tipo']];
                if ($aceitas !== [] && !in_array($nbs, $aceitas, true)) {
                    throw new NfseNacionalException($ajuste['tipo'] === '04'
                        ? 'O ajuste 04 (redutor social) só é aceito com a NBS 1.1002.10.00 (locação residencial).'
                        : "O ajuste {$ajuste['tipo']} só é aceito com a NBS 1.1002.10.00 ou 1.1002.20.00 (locação de imóvel).");
                }
            }
        }
    }

    /**
     * tribISSQN: 1 (tributável) como sempre; na locação, 4 (não incidência), porque o subitem 99 não tem ISSQN.
     * iss_tributacao troca o valor (1 ou 4). Os tipos 2 e 3 pedem campos que o pacote não monta.
     */
    private static function tribIssqn(array $d, bool $locacao, bool $issRetido): string
    {
        $valor = trim((string) ($d['iss_tributacao'] ?? ''));
        if ($valor === '') {
            $valor = $locacao ? '4' : '1';
        } elseif (!in_array($valor, ['1', '4'], true)) {
            throw new NfseNacionalException('iss_tributacao precisa ser 1 (operação tributável) ou 4 (não incidência).');
        }
        if ($valor === '4' && $issRetido) {
            throw new NfseNacionalException('Operação sem incidência de ISSQN (tribISSQN 4) não pode ter ISS retido.');
        }
        return $valor;
    }

    /** vDescCondIncond da DPS: na locação, pCopropriedade × os descontos totais (NT 009). */
    private static function descontosLocacao(\DOMElement $valores, array $loc): void
    {
        if ($loc['desc_incond'] === null && $loc['desc_cond'] === null) {
            return;
        }
        $g = self::el($valores, 'vDescCondIncond');
        if ($loc['desc_incond'] !== null) {
            self::el($g, 'vDescIncond', self::reais(self::proporcional($loc['pcop'], $loc['desc_incond'])));
        }
        if ($loc['desc_cond'] !== null) {
            self::el($g, 'vDescCond', self::reais(self::proporcional($loc['pcop'], $loc['desc_cond'])));
        }
    }

    /** IBSCBS/imovel da locação: cMun, gLocacao e as gUnidImob, na ordem do XSD 1.02. */
    private static function imovelLocacao(\DOMElement $ibsCbs, array $loc): void
    {
        $imovel = self::el($ibsCbs, 'imovel');
        self::el($imovel, 'cMun', $loc['cod_municipio']);
        $g = self::el($imovel, 'gLocacao');
        self::el($g, 'pCopropriedade', self::reais($loc['pcop']));
        self::el($g, 'vTotOper', self::reais($loc['total']));
        if ($loc['desc_incond'] !== null) {
            self::el($g, 'vDescIncondTot', self::reais($loc['desc_incond']));
        }
        if ($loc['desc_cond'] !== null) {
            self::el($g, 'vDescCondTot', self::reais($loc['desc_cond']));
        }
        if ($loc['vencimento'] !== '') {
            self::el($g, 'dVencOrig', $loc['vencimento']);
        }
        foreach ($loc['unidades'] as $u) {
            $unid = self::el($imovel, 'gUnidImob');
            if ($u['inscricao'] !== '') {
                self::el($unid, 'inscImobFisc', $u['inscricao']);
            }
            if ($u['cib'] !== '') {
                self::el($unid, 'cCIB', $u['cib']);
            } else {
                $e   = $u['endereco'];
                $end = self::el($unid, 'end');
                self::el($end, 'CEP', $e['cep']);
                self::el($end, 'xLgr', $e['logradouro']);
                self::el($end, 'nro', $e['numero']);
                if ($e['complemento'] !== '') {
                    self::el($end, 'xCpl', $e['complemento']);
                }
                if ($e['bairro'] !== '') {
                    self::el($end, 'xBairro', $e['bairro']);
                }
            }
            foreach ($u['ajustes'] as $ajuste) {
                $a = self::el($unid, 'gAjusteBCLocImoveis');
                self::el($a, 'tpAjusteBCLocImoveis', $ajuste['tipo']);
                if ($ajuste['descricao'] !== '') {
                    self::el($a, 'xTpAjusteBCLocImoveis', $ajuste['descricao']);
                }
                self::el($a, 'vAjusteBCLocImoveis', self::reais($ajuste['valor']));
            }
        }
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
