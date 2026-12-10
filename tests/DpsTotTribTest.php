<?php

namespace R2soft\NfseNacional\Tests;

use PHPUnit\Framework\TestCase;
use R2soft\NfseNacional\AssinadorXml;
use R2soft\NfseNacional\Dps;
use R2soft\NfseNacional\NfseNacionalException;

/** totTrib configurável e informações complementares, ambos opcionais (novidade da 1.5). */
class DpsTotTribTest extends TestCase
{
    private const AGORA = '2026-12-01T13:00:00-03:00';

    private static function gerar(array $troca = []): string
    {
        return Dps::xml(DpsTest::dados($troca), 'prod', new \DateTimeImmutable(self::AGORA));
    }

    /** @return array<string, string> nome local do filho => texto */
    private static function filhos(string $xml, string $caminho): array
    {
        $doc = new \DOMDocument();
        $doc->loadXML($xml);
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('n', Dps::NS);
        $no = $xp->query($caminho)->item(0);
        $filhos = [];
        foreach ($no ? $no->childNodes : [] as $filho) {
            $filhos[$filho->localName] = $filho->textContent;
        }
        return $filhos;
    }

    private function validaNoEsquema(string $xml): void
    {
        $assinado = (new AssinadorXml(CertificadoDeTeste::pfx('s'), 's'))->assinar($xml);
        $doc = new \DOMDocument();
        $doc->loadXML($assinado);
        libxml_use_internal_errors(true);
        $ok    = $doc->schemaValidate(__DIR__ . '/fixtures/xsd/DPS_v1.01.xsd');
        $erros = array_map(static fn ($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        $this->assertTrue($ok, implode("\n", $erros));
    }

    public function testSemTotTribMantemVTotTribZerado(): void
    {
        $zerado = ['vTotTribFed' => '0.00', 'vTotTribEst' => '0.00', 'vTotTribMun' => '0.00'];
        $this->assertSame($zerado, self::filhos(self::gerar(), '//n:totTrib/n:vTotTrib'));
        $this->assertSame($zerado, self::filhos(self::gerar(['tot_trib' => null]), '//n:totTrib/n:vTotTrib'));
        $this->assertSame($zerado, self::filhos(self::gerar(['tot_trib' => '']), '//n:totTrib/n:vTotTrib'));
        $this->assertSame($zerado, self::filhos(self::gerar(['tot_trib' => []]), '//n:totTrib/n:vTotTrib'));
    }

    public function testModoValorEscreveVTotTrib(): void
    {
        $xml = self::gerar(['tot_trib' => ['modo' => 'valor', 'fed' => '12.34', 'mun' => 1]]);
        $this->assertSame(['vTotTrib'], array_keys(self::filhos($xml, '//n:totTrib')));
        $this->assertSame(
            ['vTotTribFed' => '12.34', 'vTotTribEst' => '0.00', 'vTotTribMun' => '1.00'],
            self::filhos($xml, '//n:totTrib/n:vTotTrib')
        );
        $this->validaNoEsquema($xml);
    }

    public function testModoPercentualEscrevePTotTrib(): void
    {
        $xml = self::gerar(['tot_trib' => ['modo' => 'percentual', 'fed' => 4, 'est' => 0, 'mun' => 2]]);
        $this->assertSame(['pTotTrib'], array_keys(self::filhos($xml, '//n:totTrib')));
        $this->assertSame(
            ['pTotTribFed' => '4.00', 'pTotTribEst' => '0.00', 'pTotTribMun' => '2.00'],
            self::filhos($xml, '//n:totTrib/n:pTotTrib')
        );
        $this->validaNoEsquema($xml);
    }

    public function testModoSimplesEscrevePTotTribSn(): void
    {
        $xml = self::gerar(['tot_trib' => ['modo' => 'simples', 'sn' => 6]]);
        $this->assertSame(['pTotTribSN' => '6.00'], self::filhos($xml, '//n:totTrib'));
        $this->validaNoEsquema($xml);
    }

    public function testModoNaoInformarEscreveIndTotTribZero(): void
    {
        $xml = self::gerar(['tot_trib' => ['modo' => 'nao_informar']]);
        $this->assertSame(['indTotTrib' => '0'], self::filhos($xml, '//n:totTrib'));
        $this->validaNoEsquema($xml);
    }

    public static function recusas(): array
    {
        return [
            'modo desconhecido'      => [['modo' => 'x'], 'tot_trib.modo'],
            'sem modo'               => [['fed' => 1], 'tot_trib.modo'],
            'tot_trib não é array'   => ['11.50', 'tot_trib precisa ser um array'],
            'valor não numérico'     => [['modo' => 'valor', 'fed' => 'abc'], 'tot_trib.fed precisa ser um número'],
            'valor negativo'         => [['modo' => 'valor', 'fed' => -0.01], 'tot_trib.fed não pode ser negativo'],
            'percentual acima de 100' => [['modo' => 'percentual', 'fed' => 100.5], 'tot_trib.fed precisa estar entre 0 e 100'],
            'sn acima de 99.99'      => [['modo' => 'simples', 'sn' => 100], 'tot_trib.sn precisa estar entre 0 e 99.99'],
            'sn ausente'             => [['modo' => 'simples'], 'tot_trib.sn precisa ser um número'],
            'sn negativo'            => [['modo' => 'simples', 'sn' => -0.5], 'tot_trib.sn não pode ser negativo'],
        ];
    }

    /** @dataProvider recusas */
    public function testRecusaTotTribInvalido($totTrib, string $trecho): void
    {
        $this->expectException(NfseNacionalException::class);
        $this->expectExceptionMessage($trecho);
        self::gerar(['tot_trib' => $totTrib]);
    }

    public function testInformacoesComplementaresEntramComoUltimoFilhoDeServ(): void
    {
        $xml = self::gerar(['informacoes_complementares' => "  Pagamento\nvia\tPIX  "]);
        $this->assertSame(['locPrest', 'cServ', 'infoCompl'], array_keys(self::filhos($xml, '//n:serv')));
        $this->assertSame(['xInfComp' => 'Pagamento via PIX'], self::filhos($xml, '//n:serv/n:infoCompl'));
        $this->validaNoEsquema($xml);
    }

    public function testSemInformacoesComplementaresNaoCriaInfoCompl(): void
    {
        foreach ([null, '', '   '] as $valor) {
            $xml = self::gerar(['informacoes_complementares' => $valor]);
            $this->assertSame(['locPrest', 'cServ'], array_keys(self::filhos($xml, '//n:serv')));
        }
    }

    public function testInformacoesComplementaresCortamEm2000(): void
    {
        $xml = self::gerar(['informacoes_complementares' => str_repeat('a', 2500)]);
        $this->assertSame(2000, mb_strlen(self::filhos($xml, '//n:serv/n:infoCompl')['xInfComp']));
    }
}
