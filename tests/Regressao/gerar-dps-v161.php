<?php

/**
 * Grava as DPS de referência da v1.6.1 para o RegressaoDpsV161Test (entrada e saída de cada caso).
 *
 * Uso (a partir da raiz do pacote, com o src/ da v1.6.1):
 *   php tests/Regressao/gerar-dps-v161.php tests/fixtures/regressao
 */

[$script, $destino] = $argv + [null, null];
if ($destino === null || !is_dir($destino)) {
    fwrite(STDERR, "uso: php {$script} <pasta de destino>\n");
    exit(1);
}
require __DIR__ . '/../../vendor/autoload.php';

use R2soft\NfseNacional\Tests\Regressao\DpsGoldenV161;

$saida = [];
foreach (DpsGoldenV161::casos() as $nome => $caso) {
    $saida[$nome] = $caso + ['saida' => DpsGoldenV161::saida($caso)];
}
$json = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
file_put_contents($destino . '/dps-v1.6.1.json', json_encode($saida, $json) . "\n");
echo count($saida) . " casos\n";
