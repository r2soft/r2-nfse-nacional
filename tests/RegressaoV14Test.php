<?php

namespace R2soft\NfseNacional\Tests;

use PHPUnit\Framework\TestCase;
use R2soft\NfseNacional\Dps;

/**
 * Regressão da 1.4: os fixtures de tests/fixtures/regressao-1.4/ foram gerados pela
 * 1.4 antes da 1.5. Sem as chaves novas, o XML tem que continuar saindo byte a byte igual.
 */
class RegressaoV14Test extends TestCase
{
    private const AGORA = '2026-12-01T13:00:00-03:00';

    public static function casosDa14(): array
    {
        return [
            'nao-optante'           => [['competencia' => '2027-01-01', 'ibscbs_cst' => '000', 'ibscbs_cclasstrib' => '000001', 'ibscbs_cindop' => '050101', 'optante_simples_nacional' => 2], 'prod', false],
            'simples-hom-sem-nbs-cpf' => [['numero_nbs' => '', 'tomador_cpf_cnpj' => '52998224725', 'tomador_cep' => ''], 'hom', false],
            'simples-ibscbs-rtc'     => [['competencia' => '2027-01-01', 'ibscbs_cst' => '000', 'ibscbs_cclasstrib' => '000001', 'ibscbs_cindop' => '050101', 'ibscbs_cativsn' => '09', 'ibscbs_regime_sn' => 1], 'hom', true],
            'simples-prod'           => [[], 'prod', false],
            'simples-rtc'            => [[], 'hom', true],
        ];
    }

    /** @dataProvider casosDa14 */
    public function testSemChavesNovasOXmlEIgualAoDa14(array $troca, string $ambiente, bool $rtc): void
    {
        $xml = Dps::xml(DpsTest::dados($troca), $ambiente, new \DateTimeImmutable(self::AGORA), $rtc);
        $this->assertSame(file_get_contents(__DIR__ . '/fixtures/regressao-1.4/' . $this->dataName() . '.xml'), $xml);
    }
}
