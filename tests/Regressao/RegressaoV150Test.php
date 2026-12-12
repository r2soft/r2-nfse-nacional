<?php

namespace R2soft\NfseNacional\Tests\Regressao;

use PHPUnit\Framework\TestCase;

/**
 * Quem já usa o pacote não pode mudar de comportamento ao atualizar. Com a config de hoje (sem 'leiaute' nem
 * 'reenvio_leiaute_1_02'), a saída tem de ser igual à da v1.5.0 byte a byte. Isso vale para a DPS e o
 * cancelamento nos 4 cenários, para os retornos e requisições de emitir, consultar, cancelar,
 * situacaoCancelamento e xmlNfse em hom e prod, para os dados do DANFSe e para as exceções.
 * A referência sai de tests/Regressao/gerar-saida.php rodado no src/ da tag v1.5.0.
 */
class RegressaoV150Test extends TestCase
{
    private const DIR = __DIR__ . '/../fixtures/regressao';

    public function testSaidaIgualAV150ComAConfigDeHoje(): void
    {
        $esperado = json_decode((string) file_get_contents(self::DIR . '/saida-v1.5.0.json'), true);
        $atual    = json_decode((string) json_encode(SaidaDoPacote::gerar(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true);

        $this->assertSame(array_keys($esperado), array_keys($atual));
        foreach ($esperado as $caso => $saida) {
            $this->assertSame($saida, $atual[$caso], "diferente da v1.5.0: {$caso}");
        }
    }

    /** Toda classe, constante e método público da v1.5.0 continua igual; parâmetro novo só no fim e opcional. */
    public function testApiPublicaDaV150ContinuaCompativel(): void
    {
        $antes = json_decode((string) file_get_contents(self::DIR . '/api-v1.5.0.json'), true);
        $agora = SaidaDoPacote::api(__DIR__ . '/../../src');

        foreach ($antes as $classe => $def) {
            $this->assertArrayHasKey($classe, $agora, "classe removida: {$classe}");
            foreach ($def['constantes'] as $nome => $valor) {
                $this->assertSame($valor, $agora[$classe]['constantes'][$nome] ?? null, "constante mudou: {$classe}::{$nome}");
            }
            foreach ($def['metodos'] as $nome => $m) {
                $novo = $agora[$classe]['metodos'][$nome] ?? null;
                $this->assertNotNull($novo, "método removido: {$classe}::{$nome}");
                $this->assertSame($m['estatico'], $novo['estatico'], "{$classe}::{$nome}");
                $this->assertSame($m['retorno'], $novo['retorno'], "{$classe}::{$nome}");
                $this->assertSame($m['params'], array_slice($novo['params'], 0, count($m['params'])), "parâmetros mudaram: {$classe}::{$nome}");
                foreach (array_slice($novo['params'], count($m['params'])) as $extra) {
                    $this->assertTrue($extra['opcional'], "parâmetro novo obrigatório: {$classe}::{$nome}(\${$extra['nome']})");
                }
            }
        }
    }
}
