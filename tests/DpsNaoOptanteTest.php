<?php

namespace R2soft\NfseNacional\Tests;

use PHPUnit\Framework\TestCase;
use R2soft\NfseNacional\AssinadorXml;
use R2soft\NfseNacional\Dps;
use R2soft\NfseNacional\NfseNacionalException;

class DpsNaoOptanteTest extends TestCase
{
    private const AGORA = '2027-01-05T10:00:00-03:00';

    /** Comissão de corretagem de um lote, empresa fora do Simples. Dados fictícios. */
    public static function dados(array $troca = []): array
    {
        return array_merge(DpsTest::dados([
            'competencia'              => '2027-01-01',
            'valor_servicos'           => '982.13',
            'discriminacao'            => 'Comissão de corretagem',
            'codigo_municipio'         => '5218805',
            'numero_nbs'               => '1.1001.21.00',
            'item_lista_servico'       => '10.05.01',
            'optante_simples_nacional' => 2,
            'tomador_cpf_cnpj'         => '12345678901',
            'ibscbs_cst'               => '200',
            'ibscbs_cclasstrib'        => '200046',
            'ibscbs_cindop'            => '020301',
            'ibscbs_tpoper'            => '5',
            'imovel'                   => [
                'inscricao'     => '',
                'cod_municipio' => '5218805',
                'cep'           => '75.900-001',
                'logradouro'    => 'Avenida Teste',
                'numero'        => '',
                'complemento'   => 'Quadra 1 Lote 2',
                'bairro'        => 'Loteamento Teste',
            ],
        ]), $troca);
    }

    private static function gerar(array $troca = [], bool $rtc = false): string
    {
        return Dps::xml(self::dados($troca), 'hom', new \DateTimeImmutable(self::AGORA), $rtc);
    }

    private static function xp(string $xml): \DOMXPath
    {
        $doc = new \DOMDocument();
        $doc->loadXML($xml);
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('n', Dps::NS);
        return $xp;
    }

    private static function valor(\DOMXPath $xp, string $caminho): ?string
    {
        $no = $xp->query($caminho)->item(0);
        return $no ? $no->textContent : null;
    }

    private static function filhos(\DOMXPath $xp, string $caminho): array
    {
        $nomes = [];
        foreach ($xp->query($caminho)->item(0)->childNodes as $n) {
            $nomes[] = $n->localName;
        }
        return $nomes;
    }

    public function testXmlDoSimplesNaoMudou(): void
    {
        $agora = new \DateTimeImmutable('2026-11-03T15:00:00-03:00');
        $base  = __DIR__ . '/fixtures/dps/';
        $this->assertSame(file_get_contents($base . 'simples-atual.xml'), Dps::xml(DpsTest::dados(), 'prod', $agora));
        $this->assertSame(file_get_contents($base . 'simples-rtc.xml'), Dps::xml(DpsTest::dados(), 'prod', $agora, true));
    }

    public function testRegimeSemCamposDoSimples(): void
    {
        $xp = self::xp(self::gerar());
        $this->assertSame(['opSimpNac', 'regEspTrib'], self::filhos($xp, '//n:regTrib'));
        $this->assertSame('1', self::valor($xp, '//n:opSimpNac'));
        $this->assertNull(self::valor($xp, '//n:pAliq'));
        $this->assertNull(self::valor($xp, '//n:indTotTrib'));
        $this->assertSame('0.00', self::valor($xp, '//n:vTotTrib/n:vTotTribFed'));
    }

    public function testIbsCbsNoLeiauteAtual(): void
    {
        $xp = self::xp(self::gerar());
        $this->assertSame(['finNFSe', 'cIndOp', 'tpOper', 'indDest', 'imovel', 'valores'], self::filhos($xp, '//n:infDPS/n:IBSCBS'));
        $this->assertSame(['end'], self::filhos($xp, '//n:IBSCBS/n:imovel'));
        $this->assertSame(['CEP', 'xLgr', 'nro', 'xCpl', 'xBairro'], self::filhos($xp, '//n:imovel/n:end'));
        $this->assertSame('75900001', self::valor($xp, '//n:imovel/n:end/n:CEP'));
        $this->assertSame('S/N', self::valor($xp, '//n:imovel/n:end/n:nro'));
        $this->assertSame('200', self::valor($xp, '//n:IBSCBS/n:valores/n:trib/n:gIBSCBS/n:CST'));
        $this->assertSame('200046', self::valor($xp, '//n:IBSCBS/n:valores/n:trib/n:gIBSCBS/n:cClassTrib'));
        $this->assertSame(['cTribNac', 'xDescServ', 'cNBS'], self::filhos($xp, '//n:cServ'));
    }

    public function testIbsCbsNoLeiauteDaNt009(): void
    {
        $xp = self::xp(self::gerar(['imovel' => ['inscricao' => '123.456'] + self::dados()['imovel']], true));
        $this->assertSame(
            ['tpAmb', 'dhEmi', 'verAplic', 'serie', 'nDPS', 'dCompet', 'tpEmit', 'finNFSe', 'cLocEmi', 'prest', 'toma', 'indDest', 'serv', 'valores', 'IBSCBS'],
            self::filhos($xp, '//n:infDPS')
        );
        $this->assertSame(['cIndOp', 'tpOper', 'imovel', 'valores'], self::filhos($xp, '//n:infDPS/n:IBSCBS'));
        $this->assertSame(['cMun', 'gUnidImob'], self::filhos($xp, '//n:IBSCBS/n:imovel'));
        $this->assertSame(['inscImobFisc', 'end'], self::filhos($xp, '//n:gUnidImob'));
        $this->assertSame(['CST', 'cClassTrib'], self::filhos($xp, '//n:IBSCBS/n:valores/n:trib'));
        $this->assertSame(['cTribNac', 'cNBS', 'xDescServ'], self::filhos($xp, '//n:cServ'));
    }

    public function testRetencoes(): void
    {
        $xp = self::xp(self::gerar(['tomador_cpf_cnpj' => '44555666000199', 'iss_retido' => true, 'valor_irrf' => '14.73', 'valor_csll' => 9.82]));
        $this->assertSame('2', self::valor($xp, '//n:tpRetISSQN'));
        $this->assertSame(['piscofins', 'vRetIRRF', 'vRetCSLL'], self::filhos($xp, '//n:tribFed'));
        $this->assertSame('8', self::valor($xp, '//n:tpRetPisCofins'));
        $this->assertSame('14.73', self::valor($xp, '//n:vRetIRRF'));
        $this->assertSame('9.82', self::valor($xp, '//n:vRetCSLL'));
    }

    public static function issRetido(): array
    {
        return [
            'true' => [true, '2'], '1' => [1, '2'], "'1'" => ['1', '2'], "'t' do Postgres" => ['t', '2'], "'true'" => ['true', '2'],
            'false' => [false, '1'], 'null' => [null, '1'], 'vazio' => ['', '1'], '0' => [0, '1'],
            '2 (não, no Megasoft)' => [2, '1'], "'2'" => ['2', '1'], "'f' do Postgres" => ['f', '1'], "'false'" => ['false', '1'],
        ];
    }

    /** @dataProvider issRetido */
    public function testIssRetidoAceitaOsFormatosDoErp($valor, string $esperado): void
    {
        $this->assertSame($esperado, self::valor(self::xp(self::gerar(['iss_retido' => $valor])), '//n:tpRetISSQN'));
    }

    public function testSimplesComIssNaoRetidoNoFormatoDoMegasoft(): void
    {
        $agora = new \DateTimeImmutable(self::AGORA);
        $this->assertSame(Dps::xml(DpsTest::dados(), 'hom', $agora), Dps::xml(DpsTest::dados(['iss_retido' => 2]), 'hom', $agora));
    }

    public function testEnderecoTrocaCaracteresQueOEsquemaRecusa(): void
    {
        $xp = self::xp(self::gerar(['imovel' => ['logradouro' => 'Rua “São João” – Setor B'] + self::dados()['imovel']]));
        $this->assertSame('Rua "São João" - Setor B', self::valor($xp, '//n:imovel/n:end/n:xLgr'));
    }

    public function testSemRetencaoNaoLevaValoresRetidos(): void
    {
        $xp = self::xp(self::gerar());
        $this->assertSame('1', self::valor($xp, '//n:tpRetISSQN'));
        $this->assertSame('0', self::valor($xp, '//n:tpRetPisCofins'));
        $this->assertSame(['piscofins'], self::filhos($xp, '//n:tribFed'));
    }

    public static function casosDoEsquema(): array
    {
        return [
            'cpf sem retenção'     => [[]],
            'cnpj com retenções'   => [['tomador_cpf_cnpj' => '44555666000199', 'iss_retido' => true, 'valor_irrf' => 14.73, 'valor_csll' => 9.82]],
            'imóvel com inscrição' => [['imovel' => ['inscricao' => '123.456'] + self::dados()['imovel']]],
            'travessão e aspas'    => [['tomador_endereco' => 'Rua A – Setor B', 'imovel' => ['logradouro' => 'Rua “A” – Setor B', 'complemento' => 'Quadra 1… Lote 2'] + self::dados()['imovel']]],
            'corte em espaço'      => [['imovel' => ['bairro' => str_repeat('a', 59) . ' bcd'] + self::dados()['imovel']]],
            'serviço sem imóvel'   => [['item_lista_servico' => '01.07.01', 'numero_nbs' => '1.1501.30.00', 'ibscbs_cst' => '000', 'ibscbs_cclasstrib' => '000001', 'ibscbs_cindop' => '100301', 'ibscbs_tpoper' => '', 'imovel' => null]],
        ];
    }

    /** @dataProvider casosDoEsquema */
    public function testValidaNoEsquemaOficial101(array $troca): void
    {
        $xml = (new AssinadorXml(CertificadoDeTeste::pfx('s'), 's'))->assinar(self::gerar($troca));
        $doc = new \DOMDocument();
        $doc->loadXML($xml);
        libxml_use_internal_errors(true);
        $ok    = $doc->schemaValidate(__DIR__ . '/fixtures/xsd/DPS_v1.01.xsd');
        $erros = array_map(static fn($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        $this->assertTrue($ok, implode("\n", $erros));
    }

    public static function recusas(): array
    {
        $imovel = self::dados()['imovel'];
        return [
            'regime desconhecido'      => [['optante_simples_nacional' => 3], 'não optante (2)'],
            'sem NBS'                  => [['numero_nbs' => ''], 'NBS'],
            'sem CST'                  => [['ibscbs_cst' => ''], 'ibscbs_cst'],
            'sem cClassTrib'           => [['ibscbs_cclasstrib' => ''], 'ibscbs_cclasstrib'],
            'sem cIndOp'               => [['ibscbs_cindop' => ''], 'ibscbs_cindop'],
            'corretagem sem tpOper'    => [['ibscbs_tpoper' => ''], 'ibscbs_tpoper'],
            'tpOper que pede nota'     => [['ibscbs_tpoper' => '2'], 'ibscbs_tpoper'],
            'tpOper fora do subitem'   => [['item_lista_servico' => '01.07.01'], '10.05 e 17.12'],
            'sem imóvel'               => [['imovel' => null], 'endereço do imóvel'],
            'imóvel sem CEP'           => [['imovel' => ['cep' => ''] + $imovel], 'endereço do imóvel'],
            'ISS retido sem endereço'  => [['iss_retido' => true, 'tomador_cep' => ''], 'ISS retido'],
            'IR maior que o serviço'   => [['valor_irrf' => 982.13], 'menor que o valor'],
            'IR e CSLL somados'        => [['valor_irrf' => 600, 'valor_csll' => 600], 'somados'],
            'IR negativo'              => [['valor_irrf' => -5], 'valor_irrf'],
            'IR com vírgula'           => [['valor_irrf' => '14,73'], 'valor_irrf'],
            'CSLL que não é número'    => [['valor_csll' => 'abc'], 'valor_csll'],
            'ISS retido desconhecido'  => [['iss_retido' => 3], 'iss_retido'],
            'ISS retido, doc inválido' => [['iss_retido' => true, 'tomador_cpf_cnpj' => '123'], 'ISS retido'],
            'cClassTrib de outro CST'  => [['ibscbs_cst' => '000'], 'começar pelo CST'],
            'logradouro sem texto'     => [['imovel' => ['logradouro' => '★'] + $imovel], 'endereço do imóvel'],
        ];
    }

    /** @dataProvider recusas */
    public function testRecusaAntesDeEnviar(array $troca, string $trecho): void
    {
        $this->expectException(NfseNacionalException::class);
        $this->expectExceptionMessage($trecho);
        self::gerar($troca);
    }

    public function testSimplesComRetencaoEhRecusado(): void
    {
        $this->expectException(NfseNacionalException::class);
        $this->expectExceptionMessage('fora do Simples');
        Dps::xml(DpsTest::dados(['iss_retido' => true]), 'hom', new \DateTimeImmutable(self::AGORA));
    }
}
