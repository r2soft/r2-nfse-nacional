<?php

namespace R2soft\NfseNacional\Tests\Regressao;

use PHPUnit\Framework\TestCase;

/**
 * Quem já usa o pacote não pode ver a DPS mudar com a locação de imóvel: sem a chave 'locacao' nem
 * 'iss_tributacao', a DPS (ou a recusa) tem de sair byte a byte igual à da v1.6.1, nos leiautes 1.01,
 * 1.01 com RTC e 1.02, em hom e prod. A referência foi gravada por gerar-dps-v161.php no código da v1.6.1.
 */
class RegressaoDpsV161Test extends TestCase
{
    private const ARQUIVO = __DIR__ . '/../fixtures/regressao/dps-v1.6.1.json';

    /** @return array<string, array{0: array}> */
    public static function casos(): array
    {
        $casos = [];
        foreach (json_decode((string) file_get_contents(self::ARQUIVO), true) as $nome => $caso) {
            $casos[$nome] = [$caso];
        }
        return $casos;
    }

    /** @dataProvider casos */
    public function testDpsIgualAV161(array $caso): void
    {
        $this->assertSame($caso['saida'], DpsGoldenV161::saida($caso));
    }

    public function testReferenciaCobreOsCasosDeHoje(): void
    {
        $gravados = json_decode((string) file_get_contents(self::ARQUIVO), true);
        $this->assertGreaterThanOrEqual(100, count($gravados));
        $this->assertNotEmpty(array_filter($gravados, static function (array $c): bool {
            return strpos($c['saida'], '<imovel>') !== false;
        }), 'a referência precisa ter DPS de corretagem com o grupo imovel');
        $this->assertNotEmpty(array_filter($gravados, static function (array $c): bool {
            return strpos($c['saida'], 'EXCECAO: ') === 0;
        }), 'a referência precisa ter recusas');
    }
}
