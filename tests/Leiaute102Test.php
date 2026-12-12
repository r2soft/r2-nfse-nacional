<?php

namespace R2soft\NfseNacional\Tests;

use PHPUnit\Framework\TestCase;
use R2soft\NfseNacional\AssinadorXml;
use R2soft\NfseNacional\Dps;
use R2soft\NfseNacional\NfseNacionalException;
use R2soft\NfseNacional\NfseNacionalService;
use R2soft\NfseNacional\PedidoCancelamento;

/**
 * Leiaute DPS 1.02, da NT SE/CGNFS-e 009, Release 3. Ele está na produção restrita desde 07/12/2026 e na
 * produção desde 08/12/2026. A DPS e o pedido de cancelamento, assinados, são validados contra os XSD
 * oficiais (tests/fixtures/xsd) nos dois leiautes. O 1.02 segue o XSD de 08/12/2026 onde ele diverge
 * da NT: regApIBSCBSSN e cAtvSN, do item 2.4, só chegam na Release 4 (24/12/2026).
 */
class Leiaute102Test extends TestCase
{
    private const AGORA = '2027-01-05T12:00:00-03:00';

    private const CHAVE = '52118002211222333000181000000000064526110000000001';

    private const XSD = [
        Dps::LEIAUTE_101 => ['DPS' => __DIR__ . '/fixtures/xsd/DPS_v1.01.xsd', 'evento' => __DIR__ . '/fixtures/xsd/pedRegEvento_v1.01.xsd'],
        Dps::LEIAUTE_102 => ['DPS' => __DIR__ . '/fixtures/xsd/1.02/DPS_v1.02.xsd', 'evento' => __DIR__ . '/fixtures/xsd/1.02/pedRegEvento_v1.02.xsd'],
    ];

    /** @return array<string, array{0: array}> */
    public static function cenarios(): array
    {
        $simples = DpsTest::dados(['competencia' => '2027-01-01']);
        $ibsCbs  = ['ibscbs_cst' => '000', 'ibscbs_cclasstrib' => '000001', 'ibscbs_cindop' => '050101'];

        return [
            'Simples sem IBS/CBS'          => [$simples],
            'Simples com IBS/CBS'          => [array_merge($simples, $ibsCbs)],
            'Simples com atividade do SN'  => [array_merge($simples, $ibsCbs, ['ibscbs_cativsn' => '09', 'ibscbs_regime_sn' => '1'])],
            'não optante com imóvel'       => [DpsNaoOptanteTest::dados()],
        ];
    }

    /** @return array<string, array{0: array, 1: string}> */
    public static function cenariosNosDoisLeiautes(): array
    {
        $casos = [];
        foreach (self::cenarios() as $nome => [$dados]) {
            foreach ([Dps::LEIAUTE_101, Dps::LEIAUTE_102] as $leiaute) {
                $casos["{$nome} em {$leiaute}"] = [$dados, $leiaute];
            }
        }
        return $casos;
    }

    private static function assinador(): AssinadorXml
    {
        static $pfx;
        $pfx = $pfx ?? CertificadoDeTeste::pfx('s');
        return new AssinadorXml($pfx, 's');
    }

    private static function assertValidaNoEsquema(string $xml, string $xsd): void
    {
        $doc = new \DOMDocument();
        $doc->loadXML($xml);
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        $ok    = $doc->schemaValidate($xsd);
        $erros = array_map(static function (\LibXMLError $e): string {
            return trim($e->message);
        }, libxml_get_errors());
        libxml_clear_errors();
        self::assertTrue($ok, basename($xsd) . ': ' . implode(' | ', $erros));
    }

    private static function xp(string $xml): \DOMXPath
    {
        $doc = new \DOMDocument();
        $doc->loadXML($xml);
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('n', Dps::NS);
        return $xp;
    }

    /** @dataProvider cenariosNosDoisLeiautes */
    public function testDpsAssinadaValidaNoXsdOficialDoLeiaute(array $dados, string $leiaute): void
    {
        $xml = self::assinador()->assinar(Dps::xml($dados, 'hom', new \DateTimeImmutable(self::AGORA), false, $leiaute));

        self::assertValidaNoEsquema($xml, self::XSD[$leiaute]['DPS']);
        $this->assertSame($leiaute, self::xp($xml)->evaluate('string(/n:DPS/@versao)'));
    }

    /** @dataProvider cenarios */
    public function testLeiaute102LevaFinNFSeEIndDestEmInfDpsSempre(array $dados): void
    {
        $xp = self::xp(Dps::xml($dados, 'hom', new \DateTimeImmutable(self::AGORA), false, Dps::LEIAUTE_102));

        $this->assertSame('0', $xp->evaluate('string(/n:DPS/n:infDPS/n:finNFSe)'));
        $this->assertSame('0', $xp->evaluate('string(/n:DPS/n:infDPS/n:indDest)'));
        $this->assertSame(0.0, $xp->evaluate('count(//n:IBSCBS/n:finNFSe | //n:IBSCBS/n:indDest | //n:gIBSCBS)'));
    }

    public function testLeiaute102NaoLevaOsCamposDoSimplesDaRelease4(): void
    {
        [[$dados]] = [self::cenarios()['Simples com atividade do SN']];
        $xml = Dps::xml($dados, 'hom', new \DateTimeImmutable(self::AGORA), false, Dps::LEIAUTE_102);

        $this->assertStringNotContainsString('regApIBSCBSSN', $xml);
        $this->assertStringNotContainsString('cAtvSN', $xml);
    }

    public function testLeiaute101ContinuaIgualAoDeAntes(): void
    {
        $agora = new \DateTimeImmutable(self::AGORA);
        foreach (self::cenarios() as [$dados]) {
            $this->assertSame(Dps::xml($dados, 'hom', $agora), Dps::xml($dados, 'hom', $agora, false, Dps::LEIAUTE_101));
            $this->assertSame(Dps::xml($dados, 'hom', $agora, true), Dps::xml($dados, 'hom', $agora, true, Dps::LEIAUTE_101));
        }
        $this->assertSame('1.01', Dps::VERSAO);
    }

    public function testLeiauteDesconhecidoEhRecusado(): void
    {
        $this->expectException(NfseNacionalException::class);
        $this->expectExceptionMessage('Leiaute da DPS');

        Dps::xml(DpsTest::dados(), 'hom', new \DateTimeImmutable(self::AGORA), false, '1.03');
    }

    /** @return array<string, array{0: string}> */
    public static function leiautes(): array
    {
        return ['1.01' => [Dps::LEIAUTE_101], '1.02' => [Dps::LEIAUTE_102]];
    }

    /** @dataProvider leiautes */
    public function testCancelamentoAssinadoValidaNoXsdOficialDoLeiaute(string $leiaute): void
    {
        $xml = PedidoCancelamento::xml(self::CHAVE, '11222333000181', 1, 'Nota emitida com dados incorretos', 'hom', new \DateTimeImmutable(self::AGORA), $leiaute);
        $xml = self::assinador()->assinar($xml, 'infPedReg');

        self::assertValidaNoEsquema($xml, self::XSD[$leiaute]['evento']);
        $this->assertSame($leiaute, self::xp($xml)->evaluate('string(/n:pedRegEvento/@versao)'));
    }

    public function testLeiautePadraoEh101EmTodoAmbienteComoNa15(): void
    {
        $this->assertSame(Dps::LEIAUTE_101, NfseNacionalService::leiaute(['ambiente' => 'hom']));
        $this->assertSame(Dps::LEIAUTE_101, NfseNacionalService::leiaute([]));
        $this->assertSame(Dps::LEIAUTE_102, NfseNacionalService::leiaute(['ambiente' => 'hom', 'leiaute' => '1.02']));
        $this->assertSame(Dps::LEIAUTE_101, NfseNacionalService::leiaute(['ambiente' => 'prod']));
        $this->assertSame(Dps::LEIAUTE_102, NfseNacionalService::leiaute(['ambiente' => 'prod', 'leiaute' => '1.02']));
        $this->assertSame(Dps::LEIAUTE_101, NfseNacionalService::leiaute(['ambiente' => 'hom', 'leiaute' => '1.01']));
        $this->assertSame(Dps::LEIAUTE_101, NfseNacionalService::leiaute(['ambiente' => 'prod', 'leiaute' => '']));
    }

    public function testLeiauteInvalidoNaConfigEhRecusado(): void
    {
        $this->expectException(NfseNacionalException::class);

        NfseNacionalService::leiaute(['ambiente' => 'prod', 'leiaute' => '2.0']);
    }
}
