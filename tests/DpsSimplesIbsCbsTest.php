<?php

namespace R2soft\NfseNacional\Tests;

use PHPUnit\Framework\TestCase;
use R2soft\NfseNacional\AssinadorXml;
use R2soft\NfseNacional\Dps;
use R2soft\NfseNacional\NfseNacionalException;

class DpsSimplesIbsCbsTest extends TestCase
{
    private const AGORA = '2027-01-05T10:00:00-03:00';

    /** Suporte técnico, empresa do Simples, com os códigos de IBS/CBS. Dados fictícios. */
    private static function dados(array $troca = []): array
    {
        return array_merge(DpsTest::dados([
            'competencia'       => '2027-01-01',
            'ibscbs_cst'        => '000',
            'ibscbs_cclasstrib' => '000001',
            'ibscbs_cindop'     => '050101',
        ]), $troca);
    }

    private static function gerar(array $troca = [], bool $rtc = false): string
    {
        return Dps::xml(self::dados($troca), 'hom', new \DateTimeImmutable(self::AGORA), $rtc);
    }

    private static function filhos(string $xml, string $caminho): array
    {
        $doc = new \DOMDocument();
        $doc->loadXML($xml);
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('n', Dps::NS);
        $no = $xp->query($caminho)->item(0);
        $nomes = [];
        foreach ($no ? $no->childNodes : [] as $n) {
            $nomes[$n->localName] = $n->textContent;
        }
        return $nomes;
    }

    public function testGrupoNoLeiauteAtual(): void
    {
        // Campos do Simples da NT 009 não existem no 1.01, mesmo preenchidos.
        $xml = self::gerar(['ibscbs_cativsn' => '09', 'ibscbs_regime_sn' => 1]);
        $this->assertSame(['opSimpNac' => '3', 'regApTribSN' => '1', 'regEspTrib' => '0'], self::filhos($xml, '//n:regTrib'));
        $this->assertSame(['cTribNac', 'xDescServ', 'cNBS'], array_keys(self::filhos($xml, '//n:cServ')));
        $this->assertSame(['finNFSe', 'cIndOp', 'indDest', 'valores'], array_keys(self::filhos($xml, '//n:infDPS/n:IBSCBS')));
        $this->assertSame(['CST' => '000', 'cClassTrib' => '000001'], self::filhos($xml, '//n:gIBSCBS'));
    }

    public function testGrupoNoLeiauteDaNt009(): void
    {
        $xml = self::gerar(['ibscbs_cativsn' => '09', 'ibscbs_regime_sn' => 1], true);
        $this->assertSame(
            ['opSimpNac' => '3', 'regApTribSN' => '1', 'regApIBSCBSSN' => '1', 'regEspTrib' => '0'],
            self::filhos($xml, '//n:regTrib')
        );
        $servico = self::filhos($xml, '//n:cServ');
        $this->assertSame(['cTribNac', 'cNBS', 'cAtvSN', 'xDescServ'], array_keys($servico));
        $this->assertSame('09', $servico['cAtvSN']);
        $this->assertSame(
            ['tpAmb', 'dhEmi', 'verAplic', 'serie', 'nDPS', 'dCompet', 'tpEmit', 'finNFSe', 'cLocEmi', 'prest', 'toma', 'indDest', 'serv', 'valores', 'IBSCBS'],
            array_keys(self::filhos($xml, '//n:infDPS'))
        );
        $this->assertSame(['cIndOp', 'valores'], array_keys(self::filhos($xml, '//n:infDPS/n:IBSCBS')));
    }

    /** Antes da release 4 (24/12/2026) a Sefin não conhece regApIBSCBSSN e cAtvSN: sem a atividade, os dois ficam de fora. */
    public function testSemAtividadeDoSimplesNaoLevaOsCamposNovos(): void
    {
        $xml = self::gerar(['ibscbs_regime_sn' => 1], true);
        $this->assertArrayNotHasKey('regApIBSCBSSN', self::filhos($xml, '//n:regTrib'));
        $this->assertSame(['cTribNac', 'cNBS', 'xDescServ'], array_keys(self::filhos($xml, '//n:cServ')));
    }

    public function testCodigosVaziosDeixamOXmlComoAntes(): void
    {
        $vazios = ['ibscbs_cst' => '', 'ibscbs_cclasstrib' => null, 'ibscbs_cindop' => '', 'ibscbs_tpoper' => '', 'ibscbs_cativsn' => '09', 'ibscbs_regime_sn' => 1];
        $agora  = new \DateTimeImmutable(self::AGORA);
        foreach ([false, true] as $rtc) {
            $this->assertSame(Dps::xml(DpsTest::dados(), 'prod', $agora, $rtc), Dps::xml(DpsTest::dados($vazios), 'prod', $agora, $rtc));
        }
    }

    public function testValidaNoEsquemaOficial101(): void
    {
        foreach (['44555666000199', '12345678901'] as $documento) {
            $xml = (new AssinadorXml(CertificadoDeTeste::pfx('s'), 's'))->assinar(self::gerar(['tomador_cpf_cnpj' => $documento]));
            $doc = new \DOMDocument();
            $doc->loadXML($xml);
            libxml_use_internal_errors(true);
            $ok    = $doc->schemaValidate(__DIR__ . '/fixtures/xsd/DPS_v1.01.xsd');
            $erros = array_map(static fn($e) => trim($e->message), libxml_get_errors());
            libxml_clear_errors();
            libxml_use_internal_errors(false);
            $this->assertTrue($ok, implode("\n", $erros));
        }
    }

    public static function recusas(): array
    {
        return [
            'sem CST'             => [['ibscbs_cst' => ''], false, 'ibscbs_cst'],
            'sem cClassTrib'      => [['ibscbs_cclasstrib' => ''], false, 'ibscbs_cclasstrib'],
            'sem cIndOp'          => [['ibscbs_cindop' => ''], false, 'ibscbs_cindop'],
            'sem NBS'             => [['numero_nbs' => ''], false, 'NBS'],
            'atividade inválida'  => [['ibscbs_cativsn' => '9'], true, 'ibscbs_cativsn'],
            'regime inválido'     => [['ibscbs_cativsn' => '09', 'ibscbs_regime_sn' => 4], true, 'ibscbs_regime_sn'],
        ];
    }

    /** @dataProvider recusas */
    public function testRecusaAntesDeEnviar(array $troca, bool $rtc, string $trecho): void
    {
        $this->expectException(NfseNacionalException::class);
        $this->expectExceptionMessage($trecho);
        self::gerar($troca, $rtc);
    }
}
