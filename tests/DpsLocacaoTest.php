<?php

namespace R2soft\NfseNacional\Tests;

use PHPUnit\Framework\TestCase;
use R2soft\NfseNacional\AssinadorXml;
use R2soft\NfseNacional\Dps;
use R2soft\NfseNacional\NfseNacionalException;

/**
 * Locação de imóvel (NT SE/CGNFS-e 009 v1.02, item 2.6): grupo IBSCBS/imovel com cMun, gLocacao e gUnidImob,
 * só no leiaute 1.02 e no subitem 99.03. Toda DPS de locação é validada no XSD oficial 1.02.
 */
class DpsLocacaoTest extends TestCase
{
    private const AGORA = '2027-03-10T12:00:00-03:00';
    private const XSD   = __DIR__ . '/fixtures/xsd/1.02/DPS_v1.02.xsd';

    /** Boletim 5 da Coesa: sala comercial, aluguel 5.000 + IPTU 300 (01) + condomínio 800 (03) + seguro 60 = 6.160. */
    public static function dados(array $troca = [], array $trocaLocacao = []): array
    {
        $base = DpsTest::dados([
            'competencia'              => '2027-03-01',
            'valor_servicos'           => '',
            'discriminacao'            => 'Aluguel da sala 101 - março/2027 (aluguel, IPTU, condomínio e seguro)',
            'codigo_municipio'         => '2304400',
            'item_lista_servico'       => '99.03.01',
            'numero_nbs'               => '1.1002.20.00',
            'optante_simples_nacional' => 2,
            'tomador_cpf_cnpj'         => '44555666000199',
            'ibscbs_cst'               => '200',
            'ibscbs_cclasstrib'        => '200027',
            'ibscbs_cindop'            => '020101',
            'ibscbs_tpoper'            => '',
            'imovel'                   => null,
        ]);
        $base['locacao'] = array_merge([
            'cod_municipio'            => '2304400',
            'percentual_copropriedade' => 100,
            'valor_total'              => 6160.00,
            'vencimento_original'      => '2027-03-05',
            'unidades'                 => [[
                'inscricao'   => '1234567',
                'cep'         => '60.165-121',
                'logradouro'  => 'Avenida Santos Dumont',
                'numero'      => '1500',
                'complemento' => 'Sala 101',
                'bairro'      => 'Aldeota',
                'ajustes'     => [
                    ['tipo' => '01', 'valor' => 300.00],
                    ['tipo' => '03', 'valor' => 800.00],
                ],
            ]],
        ], $trocaLocacao);
        return array_merge($base, $troca);
    }

    private static function gerar(array $dados): string
    {
        return Dps::xml($dados, 'hom', new \DateTimeImmutable(self::AGORA), false, Dps::LEIAUTE_102);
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

    /** @return string[] */
    private static function filhos(\DOMXPath $xp, string $caminho): array
    {
        $nomes = [];
        foreach ($xp->query($caminho . '/*') as $no) {
            $nomes[] = $no->localName;
        }
        return $nomes;
    }

    private function assertValidaNoXsd(string $xml, string $xsd = self::XSD): void
    {
        static $pfx;
        $pfx = $pfx ?? CertificadoDeTeste::pfx('s');
        $assinado = (new AssinadorXml($pfx, 's'))->assinar($xml);
        $doc = new \DOMDocument();
        $doc->loadXML($assinado);
        libxml_use_internal_errors(true);
        $ok = $doc->schemaValidate($xsd);
        $erros = array_map(static function (\LibXMLError $e): string {
            return trim($e->message);
        }, libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        $this->assertTrue($ok, implode("\n", $erros));
    }

    /** @return array<string, array{0: array}> */
    public static function casosDoEsquema(): array
    {
        $unidade = self::dados()['locacao']['unidades'][0];
        return [
            'Boletim 5: sala comercial' => [self::dados()],
            'residencial com redutor social' => [self::dados(
                ['numero_nbs' => '1.1002.10.00', 'tomador_cpf_cnpj' => '52998224725'],
                ['valor_total' => 2500, 'unidades' => [['cib' => 'AB12CD34', 'ajustes' => [['tipo' => '04', 'valor' => 600], ['tipo' => '01', 'valor' => 120.5]]]]]
            )],
            'copropriedade de 50%' => [self::dados([], ['percentual_copropriedade' => '50', 'valor_total' => '3333.33', 'desconto_incondicionado_total' => '100.01', 'desconto_condicionado_total' => 33.33])],
            'várias unidades, sem inscrição, outros ajustes' => [self::dados([], ['unidades' => [
                ['cib' => 'ab-12-cd-34'],
                ['cep' => '60165121', 'logradouro' => 'Rua “A” – Setor B', 'ajustes' => [['tipo' => 99, 'descricao' => 'Taxa de lixo', 'valor' => 15]]],
                $unidade,
            ]])],
            'sem unidades nem vencimento' => [self::dados([], ['unidades' => [], 'vencimento_original' => ''])],
            'regime opcional 221/221001' => [self::dados(['ibscbs_cst' => '221', 'ibscbs_cclasstrib' => '221001'])],
            'Simples com IBS/CBS' => [self::dados(['optante_simples_nacional' => 1])],
            'cessão onerosa 99.03.02' => [self::dados(['item_lista_servico' => '99.03.02'])],
            'valor_servicos igual ao cálculo' => [self::dados(['valor_servicos' => '6160.00'])],
            'iss_tributacao 1 informado' => [self::dados(['iss_tributacao' => '1'])],
            'só desconto incondicionado' => [self::dados([], ['desconto_incondicionado_total' => 100])],
            'só desconto condicionado' => [self::dados([], ['desconto_condicionado_total' => 100])],
            'descontos somando o total' => [self::dados([], ['desconto_incondicionado_total' => 3080, 'desconto_condicionado_total' => 3080])],
        ];
    }

    /** @dataProvider casosDoEsquema */
    public function testDpsDeLocacaoValidaNoXsd102(array $dados): void
    {
        $this->assertValidaNoXsd(self::gerar($dados));
    }

    public function testBoletim5SalaComercial(): void
    {
        $xp = self::xp(self::gerar(self::dados()));

        $this->assertSame('6160.00', self::valor($xp, '//n:valores/n:vServPrest/n:vServ'));
        $this->assertSame(0, $xp->query('//n:valores/n:vDescCondIncond')->length);
        $this->assertSame('4', self::valor($xp, '//n:tribMun/n:tribISSQN'));
        $this->assertSame('1', self::valor($xp, '//n:tribMun/n:tpRetISSQN'));
        $this->assertSame('990301', self::valor($xp, '//n:cServ/n:cTribNac'));
        $this->assertSame('110022000', self::valor($xp, '//n:cServ/n:cNBS'));

        $this->assertSame(['cIndOp', 'imovel', 'valores'], self::filhos($xp, '//n:infDPS/n:IBSCBS'));
        $this->assertSame('020101', self::valor($xp, '//n:IBSCBS/n:cIndOp'));
        $this->assertSame(['cMun', 'gLocacao', 'gUnidImob'], self::filhos($xp, '//n:IBSCBS/n:imovel'));
        $this->assertSame('2304400', self::valor($xp, '//n:imovel/n:cMun'));
        $this->assertSame(['pCopropriedade', 'vTotOper', 'dVencOrig'], self::filhos($xp, '//n:imovel/n:gLocacao'));
        $this->assertSame('100.00', self::valor($xp, '//n:gLocacao/n:pCopropriedade'));
        $this->assertSame('6160.00', self::valor($xp, '//n:gLocacao/n:vTotOper'));
        $this->assertSame('2027-03-05', self::valor($xp, '//n:gLocacao/n:dVencOrig'));

        $this->assertSame(['inscImobFisc', 'end', 'gAjusteBCLocImoveis', 'gAjusteBCLocImoveis'], self::filhos($xp, '//n:gUnidImob'));
        $this->assertSame(['CEP', 'xLgr', 'nro', 'xCpl', 'xBairro'], self::filhos($xp, '//n:gUnidImob/n:end'));
        $this->assertSame('60165121', self::valor($xp, '//n:gUnidImob/n:end/n:CEP'));
        $this->assertSame(['01', '300.00'], [self::valor($xp, '//n:gAjusteBCLocImoveis[1]/n:tpAjusteBCLocImoveis'), self::valor($xp, '//n:gAjusteBCLocImoveis[1]/n:vAjusteBCLocImoveis')]);
        $this->assertSame(['03', '800.00'], [self::valor($xp, '//n:gAjusteBCLocImoveis[2]/n:tpAjusteBCLocImoveis'), self::valor($xp, '//n:gAjusteBCLocImoveis[2]/n:vAjusteBCLocImoveis')]);
        $this->assertSame('200', self::valor($xp, '//n:IBSCBS/n:valores/n:trib/n:CST'));
        $this->assertSame('200027', self::valor($xp, '//n:IBSCBS/n:valores/n:trib/n:cClassTrib'));
    }

    public function testResidencialComRedutorSocialECib(): void
    {
        $dados = self::casosDoEsquema()['residencial com redutor social'][0];
        $xp    = self::xp(self::gerar($dados));

        $this->assertSame('110021000', self::valor($xp, '//n:cServ/n:cNBS'));
        $this->assertSame('2500.00', self::valor($xp, '//n:vServPrest/n:vServ'));
        $this->assertSame(['cCIB', 'gAjusteBCLocImoveis', 'gAjusteBCLocImoveis'], self::filhos($xp, '//n:gUnidImob'));
        $this->assertSame('AB12CD34', self::valor($xp, '//n:gUnidImob/n:cCIB'));
        $this->assertSame('04', self::valor($xp, '//n:gAjusteBCLocImoveis[1]/n:tpAjusteBCLocImoveis'));
        $this->assertSame('600.00', self::valor($xp, '//n:gAjusteBCLocImoveis[1]/n:vAjusteBCLocImoveis'));
        $this->assertSame('120.50', self::valor($xp, '//n:gAjusteBCLocImoveis[2]/n:vAjusteBCLocImoveis'));
    }

    /**
     * Aluguel residencial menor que o redutor social: o ajuste 04 é o valor usado na base (NT 009, "valor monetário
     * utilizado"), limitado por quem chama a valor_total menos os outros ajustes. Limitado, passa no XSD 1.02;
     * com o redutor cheio do mês, a soma dos ajustes passa do total e a nota é recusada.
     */
    public function testRedutorSocialMaiorQueOAluguelLimitadoAoTotal(): void
    {
        $residencial = static function (float $redutor): array {
            return self::dados(
                ['numero_nbs' => '1.1002.10.00', 'tomador_cpf_cnpj' => '52998224725'],
                ['valor_total' => 500.00, 'unidades' => [['cib' => 'AB12CD34', 'ajustes' => [['tipo' => '04', 'valor' => $redutor]]]]]
            );
        };

        $xml = self::gerar($residencial(500.00));
        $xp  = self::xp($xml);
        $this->assertSame('500.00', self::valor($xp, '//n:vServPrest/n:vServ'));
        $this->assertSame('04', self::valor($xp, '//n:gAjusteBCLocImoveis/n:tpAjusteBCLocImoveis'));
        $this->assertSame('500.00', self::valor($xp, '//n:gAjusteBCLocImoveis/n:vAjusteBCLocImoveis'));
        $this->assertValidaNoXsd($xml);

        $this->expectException(NfseNacionalException::class);
        $this->expectExceptionMessage('não podem passar de locacao.valor_total');
        self::gerar($residencial(651.00));
    }

    /** vServ = pCopropriedade × vTotOper, e os descontos na mesma proporção, arredondados meio para cima. */
    public function testCopropriedadeCalculaVServEDescontosProporcionais(): void
    {
        $xp = self::xp(self::gerar(self::casosDoEsquema()['copropriedade de 50%'][0]));

        $this->assertSame('50.00', self::valor($xp, '//n:gLocacao/n:pCopropriedade'));
        $this->assertSame('3333.33', self::valor($xp, '//n:gLocacao/n:vTotOper'));
        $this->assertSame('1666.67', self::valor($xp, '//n:vServPrest/n:vServ'));
        $this->assertSame(['pCopropriedade', 'vTotOper', 'vDescIncondTot', 'vDescCondTot', 'dVencOrig'], self::filhos($xp, '//n:imovel/n:gLocacao'));
        $this->assertSame('100.01', self::valor($xp, '//n:gLocacao/n:vDescIncondTot'));
        $this->assertSame('33.33', self::valor($xp, '//n:gLocacao/n:vDescCondTot'));
        $this->assertSame(['vDescIncond', 'vDescCond'], self::filhos($xp, '//n:valores/n:vDescCondIncond'));
        $this->assertSame('50.01', self::valor($xp, '//n:vDescCondIncond/n:vDescIncond'));
        $this->assertSame('16.67', self::valor($xp, '//n:vDescCondIncond/n:vDescCond'));
        $this->assertSame(['vServPrest', 'vDescCondIncond', 'trib'], self::filhos($xp, '//n:infDPS/n:valores'));
    }

    public function testArredondamentoDoPercentualQuebrado(): void
    {
        $xp = self::xp(self::gerar(self::dados([], ['percentual_copropriedade' => 33.33, 'valor_total' => 1000, 'unidades' => []])));

        $this->assertSame('33.33', self::valor($xp, '//n:gLocacao/n:pCopropriedade'));
        $this->assertSame('333.30', self::valor($xp, '//n:vServPrest/n:vServ'));

        $xp = self::xp(self::gerar(self::dados([], ['percentual_copropriedade' => 12.5, 'valor_total' => '0.04', 'unidades' => []])));
        $this->assertSame('0.01', self::valor($xp, '//n:vServPrest/n:vServ'));
    }

    public function testVariasUnidadesNaOrdemInformada(): void
    {
        $xp = self::xp(self::gerar(self::casosDoEsquema()['várias unidades, sem inscrição, outros ajustes'][0]));

        $this->assertSame(3, $xp->query('//n:gUnidImob')->length);
        $this->assertSame(['cCIB'], self::filhos($xp, '//n:gUnidImob[1]'));
        $this->assertSame('AB12CD34', self::valor($xp, '//n:gUnidImob[1]/n:cCIB'));
        $this->assertSame(['end', 'gAjusteBCLocImoveis'], self::filhos($xp, '//n:gUnidImob[2]'));
        $this->assertSame(['CEP', 'xLgr', 'nro'], self::filhos($xp, '//n:gUnidImob[2]/n:end'));
        $this->assertSame('Rua "A" - Setor B', self::valor($xp, '//n:gUnidImob[2]/n:end/n:xLgr'));
        $this->assertSame('S/N', self::valor($xp, '//n:gUnidImob[2]/n:end/n:nro'));
        $this->assertSame(['tpAjusteBCLocImoveis', 'xTpAjusteBCLocImoveis', 'vAjusteBCLocImoveis'], self::filhos($xp, '//n:gUnidImob[2]/n:gAjusteBCLocImoveis'));
        $this->assertSame('99', self::valor($xp, '//n:gUnidImob[2]/n:gAjusteBCLocImoveis/n:tpAjusteBCLocImoveis'));
        $this->assertSame('Taxa de lixo', self::valor($xp, '//n:gUnidImob[2]/n:gAjusteBCLocImoveis/n:xTpAjusteBCLocImoveis'));
    }

    public function testSemUnidadesLevaSoCMunEGLocacao(): void
    {
        $xp = self::xp(self::gerar(self::casosDoEsquema()['sem unidades nem vencimento'][0]));

        $this->assertSame(['cMun', 'gLocacao'], self::filhos($xp, '//n:IBSCBS/n:imovel'));
        $this->assertSame(['pCopropriedade', 'vTotOper'], self::filhos($xp, '//n:imovel/n:gLocacao'));
    }

    public function testIssTributacaoTrocaOValor(): void
    {
        $xp = self::xp(self::gerar(self::dados(['iss_tributacao' => 1])));
        $this->assertSame('1', self::valor($xp, '//n:tribMun/n:tribISSQN'));
    }

    public function testPercentualPadraoEh100(): void
    {
        $dados = self::dados();
        unset($dados['locacao']['percentual_copropriedade']);
        $xp = self::xp(self::gerar($dados));

        $this->assertSame('100.00', self::valor($xp, '//n:gLocacao/n:pCopropriedade'));
        $this->assertSame('6160.00', self::valor($xp, '//n:vServPrest/n:vServ'));
    }

    /** iss_tributacao também vale fora da locação; sem ela, nada muda (o golden da v1.6.1 garante). */
    public function testIssTributacao4ForaDaLocacaoValidaNoXsd(): void
    {
        $dados = DpsNaoOptanteTest::dados(['item_lista_servico' => '01.07.01', 'numero_nbs' => '1.1501.30.00', 'ibscbs_cst' => '000', 'ibscbs_cclasstrib' => '000001', 'ibscbs_cindop' => '100301', 'ibscbs_tpoper' => '', 'imovel' => null, 'iss_tributacao' => '4']);
        $xml   = self::gerar($dados);

        $this->assertSame('4', self::valor(self::xp($xml), '//n:tribMun/n:tribISSQN'));
        $this->assertValidaNoXsd($xml);
    }

    /**
     * iss_tributacao 4 também nos leiautes 1.01 e 1.01 com RTC: o TSTribISSQN do XSD 1.01 já tem o 4.
     * O 1.01 puro é validado no XSD oficial; o reenvio RTC não segue esse XSD (como nos outros testes), então só confere o valor.
     */
    public function testIssTributacao4NoLeiaute101(): void
    {
        $dados = DpsNaoOptanteTest::dados(['item_lista_servico' => '01.07.01', 'numero_nbs' => '1.1501.30.00', 'ibscbs_cst' => '000', 'ibscbs_cclasstrib' => '000001', 'ibscbs_cindop' => '100301', 'ibscbs_tpoper' => '', 'imovel' => null, 'iss_tributacao' => '4']);
        $agora = new \DateTimeImmutable(self::AGORA);

        $xml = Dps::xml($dados, 'hom', $agora, false, Dps::LEIAUTE_101);
        $this->assertSame('4', self::valor(self::xp($xml), '//n:tribMun/n:tribISSQN'));
        $this->assertValidaNoXsd($xml, __DIR__ . '/fixtures/xsd/DPS_v1.01.xsd');

        $rtc = Dps::xml($dados, 'hom', $agora, true, Dps::LEIAUTE_101);
        $this->assertSame('4', self::valor(self::xp($rtc), '//n:tribMun/n:tribISSQN'));
    }

    /** Valores com mais de 2 casas são arredondados a centavos, meio para cima, como o resto do pacote. */
    public function testValoresComMaisDeDuasCasasArredondamACentavos(): void
    {
        $xp = self::xp(self::gerar(self::dados([], [
            'valor_total'                   => '6160.005',
            'desconto_incondicionado_total' => 10.004,
            'unidades'                      => [['cib' => 'AB12CD34', 'ajustes' => [['tipo' => '01', 'valor' => '300.125']]]],
        ])));

        $this->assertSame('6160.01', self::valor($xp, '//n:gLocacao/n:vTotOper'));
        $this->assertSame('6160.01', self::valor($xp, '//n:vServPrest/n:vServ'));
        $this->assertSame('10.00', self::valor($xp, '//n:gLocacao/n:vDescIncondTot'));
        $this->assertSame('300.13', self::valor($xp, '//n:gAjusteBCLocImoveis/n:vAjusteBCLocImoveis'));
    }

    public function testLocacaoVaziaOuNulaEhComoSemLocacao(): void
    {
        $corretagem = DpsNaoOptanteTest::dados();
        $agora      = new \DateTimeImmutable(self::AGORA);
        $esperado   = Dps::xml($corretagem, 'hom', $agora, false, Dps::LEIAUTE_102);

        foreach ([null, '', []] as $vazio) {
            $this->assertSame($esperado, Dps::xml($corretagem + ['locacao' => $vazio], 'hom', $agora, false, Dps::LEIAUTE_102));
        }
    }

    /** @return array<string, array{0: array, 1: string}> */
    public static function recusas(): array
    {
        $unidade = self::dados()['locacao']['unidades'][0];
        $comAjuste = static function (array $ajuste) use ($unidade): array {
            return ['unidades' => [['ajustes' => [$ajuste]] + $unidade]];
        };
        return [
            'locação não é array'           => [self::dados(['locacao' => 'sim']), 'locacao precisa ser um array'],
            'fora do subitem 99.03'         => [self::dados(['item_lista_servico' => '99.04.01']), 'subitem 99.03'],
            'cIndOp sem imóvel'             => [self::dados(['ibscbs_cindop' => '100301']), 'operação com imóvel'],
            'Simples sem IBS/CBS'           => [self::dados(['optante_simples_nacional' => 1, 'ibscbs_cst' => '', 'ibscbs_cclasstrib' => '', 'ibscbs_cindop' => '']), 'exige o grupo IBS/CBS'],
            'imóvel da corretagem junto'    => [self::dados(['imovel' => DpsNaoOptanteTest::dados()['imovel']]), 'não em imovel'],
            'tpOper na locação'             => [self::dados(['ibscbs_tpoper' => '5']), 'ibscbs_tpoper'],
            'sem município do imóvel'       => [self::dados([], ['cod_municipio' => '230440']), 'locacao.cod_municipio'],
            'percentual zero'               => [self::dados([], ['percentual_copropriedade' => 0]), 'percentual_copropriedade'],
            'percentual acima de 100'       => [self::dados([], ['percentual_copropriedade' => 100.01]), 'percentual_copropriedade'],
            'percentual não numérico'       => [self::dados([], ['percentual_copropriedade' => 'metade']), 'percentual_copropriedade'],
            'sem valor total'               => [self::dados([], ['valor_total' => '']), 'locacao.valor_total é obrigatório'],
            'valor total zero'              => [self::dados([], ['valor_total' => 0]), 'locacao.valor_total precisa ser maior que zero'],
            'valor total com vírgula'       => [self::dados([], ['valor_total' => '6.160,00']), 'locacao.valor_total precisa ser um número'],
            'valor total acima do teto'     => [self::dados([], ['valor_total' => 1e15]), 'limite'],
            'desconto maior que o total'    => [self::dados([], ['desconto_incondicionado_total' => 7000]), 'desconto_incondicionado_total não pode passar'],
            'descontos somados acima do total' => [self::dados([], ['desconto_incondicionado_total' => 3080, 'desconto_condicionado_total' => 3080.01]), 'descontos da locação, somados'],
            'vencimento inválido'           => [self::dados([], ['vencimento_original' => '2027-02-30']), 'vencimento_original'],
            'vencimento em outro formato'   => [self::dados([], ['vencimento_original' => '05/03/2027']), 'vencimento_original'],
            'valor_servicos divergente'     => [self::dados(['valor_servicos' => '5060.00']), 'diverge'],
            'unidades não é lista'          => [self::dados([], ['unidades' => 'sala 101']), 'locacao.unidades precisa ser uma lista'],
            'mais de 99 unidades'           => [self::dados([], ['unidades' => array_fill(0, 100, ['cib' => 'AB12CD34'])]), 'no máximo 99'],
            'unidade sem CIB nem endereço'  => [self::dados([], ['unidades' => [['inscricao' => '1']]]), 'informe o CIB'],
            'unidade com CIB e endereço'    => [self::dados([], ['unidades' => [['cib' => 'AB12CD34'] + $unidade]]), 'não os dois'],
            'CIB com número do endereço'    => [self::dados([], ['unidades' => [['cib' => 'AB12CD34', 'numero' => '1500']]]), 'não os dois'],
            'CIB com complemento'           => [self::dados([], ['unidades' => [['cib' => 'AB12CD34', 'complemento' => 'Sala 101']]]), 'não os dois'],
            'CIB com bairro'                => [self::dados([], ['unidades' => [['cib' => 'AB12CD34', 'bairro' => 'Aldeota']]]), 'não os dois'],
            'CIB com tamanho errado'        => [self::dados([], ['unidades' => [['cib' => 'AB12CD3']]]), 'cib precisa ter 8'],
            'endereço sem CEP'              => [self::dados([], ['unidades' => [['cep' => ''] + $unidade]]), 'CEP (8 dígitos) e logradouro'],
            'mais de 10 ajustes'            => [self::dados([], ['unidades' => [['ajustes' => array_fill(0, 11, ['tipo' => '01', 'valor' => 1])] + $unidade]]), 'no máximo 10'],
            'tipo de ajuste desconhecido'   => [self::dados([], $comAjuste(['tipo' => '05', 'valor' => 1])), '.tipo precisa ser'],
            'ajuste sem valor'              => [self::dados([], $comAjuste(['tipo' => '01', 'valor' => 0])), '.valor precisa ser maior que zero'],
            'descrição fora do tipo 99'     => [self::dados([], $comAjuste(['tipo' => '01', 'descricao' => 'IPTU', 'valor' => 1])), 'só é aceita no tipo 99'],
            'tipo 99 sem descrição'         => [self::dados([], $comAjuste(['tipo' => '99', 'valor' => 1])), 'obrigatória no tipo 99'],
            'ajustes acima do total'        => [self::dados([], $comAjuste(['tipo' => '01', 'valor' => 6160.01])), 'não podem passar de locacao.valor_total'],
            'redutor social não residencial' => [self::dados([], $comAjuste(['tipo' => '04', 'valor' => 600])), 'redutor social'],
            'IPTU com outra NBS'            => [self::dados(['numero_nbs' => '1.1001.21.00']), 'NBS 1.1002.10.00 ou 1.1002.20.00'],
            'iss_tributacao inválido'       => [self::dados(['iss_tributacao' => '2']), 'iss_tributacao precisa ser 1'],
            'não incidência com ISS retido' => [self::dados(['iss_retido' => true]), 'tribISSQN 4'],
        ];
    }

    /** @dataProvider recusas */
    public function testRecusaAntesDeEnviar(array $dados, string $trecho): void
    {
        $this->expectException(NfseNacionalException::class);
        $this->expectExceptionMessage($trecho);
        self::gerar($dados);
    }

    /** @dataProvider leiautesSemLocacao */
    public function testLocacaoSoNoLeiaute102(bool $rtc): void
    {
        $this->expectException(NfseNacionalException::class);
        $this->expectExceptionMessage('só existe no leiaute 1.02');
        Dps::xml(self::dados(), 'hom', new \DateTimeImmutable(self::AGORA), $rtc, Dps::LEIAUTE_101);
    }

    /** @return array<string, array{0: bool}> */
    public static function leiautesSemLocacao(): array
    {
        return ['1.01' => [false], '1.01 com RTC' => [true]];
    }
}
