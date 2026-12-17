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
    private const TOTAL_DE_CASOS = 258;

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
        // Contagem exata: um arquivo truncado ou com casos removidos não passa despercebido.
        $this->assertCount(self::TOTAL_DE_CASOS, $gravados);
        foreach ($gravados as $nome => $caso) {
            foreach (['dados', 'ambiente', 'rtc', 'leiaute', 'saida'] as $campo) {
                $this->assertArrayHasKey($campo, $caso, "caso {$nome} sem {$campo}");
            }
            $this->assertIsArray($caso['dados'], "caso {$nome}");
            $this->assertIsString($caso['saida'], "caso {$nome}");
        }
        // Cada caso gravado ainda existe na lista que o gerou (os dados de hoje podem ganhar casos novos, não perder).
        $this->assertSame([], array_values(array_diff(array_keys($gravados), array_keys(DpsGoldenV161::casos()))));
        foreach (['hom 1.01', 'hom 1.01-rtc', 'hom 1.02', 'prod 1.01', 'prod 1.01-rtc', 'prod 1.02'] as $modo) {
            $this->assertNotEmpty(array_filter(array_keys($gravados), static function (string $nome) use ($modo): bool {
                return substr($nome, -strlen($modo) - 2) === "[{$modo}]";
            }), "a referência precisa ter casos em {$modo}");
        }
        $this->assertNotEmpty(array_filter($gravados, static function (array $c): bool {
            return strpos($c['saida'], '<imovel>') !== false;
        }), 'a referência precisa ter DPS de corretagem com o grupo imovel');
        $this->assertNotEmpty(array_filter($gravados, static function (array $c): bool {
            return strpos($c['saida'], 'EXCECAO: ') === 0;
        }), 'a referência precisa ter recusas');
    }
}
