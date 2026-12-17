<?php

namespace R2soft\NfseNacional\Tests\Regressao;

use R2soft\NfseNacional\Dps;
use R2soft\NfseNacional\NfseNacionalException;
use R2soft\NfseNacional\Tests\DpsNaoOptanteTest;
use R2soft\NfseNacional\Tests\DpsTest;
use R2soft\NfseNacional\Tests\Leiaute102Test;
use R2soft\NfseNacional\Tests\RegressaoV14Test;

/**
 * DPS de referência ("golden") da v1.6.1, gravadas antes da locação de imóvel (NT 009, gLocacao).
 * Cada caso guarda a entrada e a saída: o teste gera de novo a partir da entrada gravada, sem depender
 * dos data providers. A saída é o XML ou "EXCECAO: <mensagem>".
 *
 * Gerar (só no código da v1.6.1): php tests/Regressao/gerar-dps-v161.php tests/fixtures/regressao
 */
final class DpsGoldenV161
{
    public const AGORA = '2027-01-05T12:00:00-03:00';

    /** @return array<string, array{dados: array, ambiente: string, rtc: bool, leiaute: string}> */
    public static function casos(): array
    {
        $bases = [];
        $bases['simples'] = DpsTest::dados();
        foreach (Leiaute102Test::cenarios() as $nome => [$dados]) {
            $bases["leiaute102/{$nome}"] = $dados;
        }
        foreach (DpsNaoOptanteTest::casosDoEsquema() as $nome => [$troca]) {
            $bases["nao-optante/{$nome}"] = DpsNaoOptanteTest::dados($troca);
        }
        foreach (RegressaoV14Test::casosDa14() as $nome => [$troca]) {
            $bases["v14/{$nome}"] = DpsTest::dados($troca);
        }
        $bases['corretagem/cindop 020101'] = DpsNaoOptanteTest::dados(['ibscbs_cindop' => '020101']);
        $bases['corretagem/17.12 tpOper 1'] = DpsNaoOptanteTest::dados(['item_lista_servico' => '17.12.01', 'ibscbs_tpoper' => '1']);
        $bases['simples/info complementar'] = DpsTest::dados(['informacoes_complementares' => 'Parcela 3 de 12']);
        $totTrib = [
            'valor'        => ['modo' => 'valor', 'fed' => 10.5, 'est' => 0, 'mun' => 2.25],
            'percentual'   => ['modo' => 'percentual', 'fed' => 13.45, 'est' => 0, 'mun' => 2],
            'simples'      => ['modo' => 'simples', 'sn' => 6.5],
            'nao_informar' => ['modo' => 'nao_informar'],
        ];
        foreach ($totTrib as $nome => $config) {
            $bases["tot_trib/{$nome}"] = DpsTest::dados(['tot_trib' => $config]);
        }
        foreach (DpsNaoOptanteTest::recusas() as $nome => [$troca]) {
            $bases["recusa/{$nome}"] = DpsNaoOptanteTest::dados($troca);
        }

        $modos = [
            '1.01'     => [false, Dps::LEIAUTE_101],
            '1.01-rtc' => [true, Dps::LEIAUTE_101],
            '1.02'     => [false, Dps::LEIAUTE_102],
        ];
        $casos = [];
        foreach ($bases as $nome => $dados) {
            foreach (['hom', 'prod'] as $ambiente) {
                foreach ($modos as $modo => [$rtc, $leiaute]) {
                    $casos["{$nome} [{$ambiente} {$modo}]"] = ['dados' => $dados, 'ambiente' => $ambiente, 'rtc' => $rtc, 'leiaute' => $leiaute];
                }
            }
        }
        return $casos;
    }

    public static function saida(array $caso): string
    {
        try {
            return Dps::xml($caso['dados'], $caso['ambiente'], new \DateTimeImmutable(self::AGORA), $caso['rtc'], $caso['leiaute']);
        } catch (NfseNacionalException $e) {
            return 'EXCECAO: ' . $e->getMessage();
        }
    }
}
