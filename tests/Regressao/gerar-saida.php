<?php

/**
 * Grava a saída de referência de um src/ do pacote, para o RegressaoV150Test.
 *
 * Uso (a partir da raiz do pacote):
 *   git archive v1.5.0 src | tar -x -C /tmp/nfse-v150
 *   php tests/Regressao/gerar-saida.php /tmp/nfse-v150/src tests/fixtures/regressao
 *
 * As classes R2soft\NfseNacional\* vêm do src/ informado; os testes e o vendor, desta cópia.
 */

[$script, $src, $destino] = $argv + [null, null, null];
if ($src === null || $destino === null || !is_dir($src)) {
    fwrite(STDERR, "uso: php {$script} <src do pacote> <pasta de destino>\n");
    exit(1);
}
$src = rtrim(realpath($src), '/');

spl_autoload_register(static function (string $classe) use ($src): void {
    $prefixo = 'R2soft\\NfseNacional\\';
    if (strpos($classe, $prefixo) !== 0 || strpos($classe, $prefixo . 'Tests\\') === 0) {
        return;
    }
    $arquivo = $src . '/' . str_replace('\\', '/', substr($classe, strlen($prefixo))) . '.php';
    if (is_file($arquivo)) {
        require $arquivo;
    }
}, true, true);
require __DIR__ . '/../../vendor/autoload.php';

use R2soft\NfseNacional\Tests\Regressao\SaidaDoPacote;

$json = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
file_put_contents($destino . '/saida-v1.5.0.json', json_encode(SaidaDoPacote::gerar(), $json) . "\n");
file_put_contents($destino . '/api-v1.5.0.json', json_encode(SaidaDoPacote::api($src), $json) . "\n");
echo "ok\n";
