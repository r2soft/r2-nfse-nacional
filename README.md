# r2soft/nfse-nacional

Emissão de NFS-e pelo padrão nacional (API Sefin Nacional): DPS 1.01 assinada (XMLDSig RSA-SHA256), enviada com mTLS usando o certificado A1 da empresa.

Tem o mesmo contrato do `r2soft/nfse-megasoft`. O consumer da fila escolhe o provedor pela configuração da empresa.

```php
$service = new \R2soft\NfseNacional\NfseNacionalService();
$r = $service->emitir(
    ['ambiente' => 'prod', 'certificado_conteudo' => $pfxBinario, 'certificado_senha' => $senha],
    $dadosRps // numero_rps, serie, competencia, valor_servicos, discriminacao, codigo_municipio,
              // item_lista_servico, numero_nbs, optante_simples_nacional, prestador_*, tomador_*
);
// $r: sucesso, numero_nfse, codigo_verificacao (chave de acesso, 50 dígitos), xml_envio, xml_retorno, mensagem
```


- `mensagem` começando por `Sem resposta da Sefin:` quer dizer que a nota pode ter saído. Antes de gravar erro, chame `consultar()` com `numero_rps`, `serie`, `codigo_municipio`, `prestador_cpf_cnpj` e `prestador_tipo`.
- Esquema da reforma tributária: se a Sefin recusar com E1235 pedindo `finNFSe`, a DPS é reenviada uma vez no leiaute novo (com `finNFSe`; o Simples sem IBS/CBS vai sem `cNBS`). Em 11/2026 a produção restrita já usa esse esquema e a produção ainda não.
- Regimes: Simples Nacional ME/EPP (`optante_simples_nacional` = 1), sem retenção, e não optante (= 2). MEI lança `NfseNacionalException`.
- Simples com IBS/CBS: `ibscbs_cst`, `ibscbs_cclasstrib` e `ibscbs_cindop` juntos ligam o grupo (exige `numero_nbs`). Sem os três, o XML é o mesmo de antes. No leiaute da NT 009, `ibscbs_cativsn` (2 dígitos) e `ibscbs_regime_sn` (1, 2 ou 3) vão juntos quando a atividade estiver preenchida.
- Não optante: `numero_nbs`, `ibscbs_cst`, `ibscbs_cclasstrib` e `ibscbs_cindop` são obrigatórios. `ibscbs_tpoper` (1, 4 ou 5) é obrigatório nos subitens 10.05 e 17.12. `imovel` é obrigatório quando o `cIndOp` é de operação com imóvel.
- Retenções (só não optante): `iss_retido` (bool; também aceita 1 = sim e 2 = não, como no Megasoft), `valor_irrf` e `valor_csll` (número com ponto decimal).
- `ambiente`: `prod` usa sefin.nfse.gov.br; qualquer outro valor usa a produção restrita.
- Link público da nota: `https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave={chave}`.

## Novidades da 1.5 (opcionais, compatível com 1.4)

Tudo abaixo é opcional: sem as chaves novas, o XML da DPS e os retornos saem iguais aos da 1.4.

- **Tributos aproximados (`tot_trib`)** — por padrão a DPS continua saindo com `vTotTrib` zerado. Com a chave `tot_trib`, o grupo `totTrib` sai em um dos quatro formatos do esquema:

```php
$dadosRps['tot_trib'] = ['modo' => 'percentual', 'fed' => 4, 'est' => 0, 'mun' => 2]; // pTotTrib 4.00 / 0.00 / 2.00
$dadosRps['tot_trib'] = ['modo' => 'simples', 'sn' => 6];                              // pTotTribSN 6.00 (0 a 99.99)
// ['modo' => 'valor', 'fed' => ..., 'est' => ..., 'mun' => ...] em R$ vira vTotTrib;
// ['modo' => 'nao_informar'] vira indTotTrib 0.
```

- **Informações complementares (`informacoes_complementares`)** — texto livre (até 2000 caracteres) que entra em `serv/infoCompl/xInfComp`; vazio ou ausente não cria o elemento.
- **Situação de cancelamento (`situacaoCancelamento`)** — o `consultar()` continua devolvendo `cancelada => false` sem olhar eventos. Para saber se a nota foi cancelada de verdade (eventos 101101 cancelamento, 105102 cancelamento por substituição e 105104 cancelamento deferido por análise fiscal):

```php
$r = $service->situacaoCancelamento($config, $chaveAcesso);
// $r: ['cancelada' => bool|null, 'mensagem' => ?string]
// true = algum dos três eventos encontrado (a mensagem diz qual); false = os três responderam 404;
// null = inconclusivo (sem resposta, 5xx ou resposta não reconhecível): não marque nem desmarque cancelada com isso.
```

## Cancelamento

```php
$r = $service->cancelar(
    ['ambiente' => 'prod', 'certificado_conteudo' => $pfxBinario, 'certificado_senha' => $senha],
    ['chave' => $chaveAcesso, 'prestador_cpf_cnpj' => '11222333000181', 'motivo_codigo' => 1, 'motivo_texto' => 'Motivo com 15 a 255 caracteres']
);
// $r: sucesso, xml_envio, xml_retorno, mensagem
```

- `motivo_codigo`: 1 (Erro na Emissão), 2 (Serviço não Prestado) ou 9 (Outros). Envia o evento 101101 (`pedRegEvento` 1.01) assinado.
- Vale a mesma regra do `Sem resposta da Sefin:` — o cancelamento pode ter sido registrado; consulte a nota antes de tratar como erro.

## PDF da NFS-e (DANFSe v2.0)

A API de DANFSe do ADN foi suspensa em 03/08/2026 (NT SE/CGNFS-e 008/2026 v1.02), e cada emissor gera o próprio. O PDF é montado a partir do XML da NFS-e: A4, uma página, com QR Code da consulta pública.

```php
use R2soft\NfseNacional\Danfse\DanfseGerador;

$pdf = (new DanfseGerador())->gerarPdf($xmlNfse);                          // bytes "%PDF..."
$pdf = (new DanfseGerador())->gerarPdf($xmlNfse, ['cancelada' => true]);   // marca d'água CANCELADA
$pdf = (new DanfseGerador())->gerarPdf($xmlNfse, ['substituida' => true]); // marca d'água SUBSTITUÍDA
```

- `$xmlNfse` é o XML da NFS-e (raiz `<NFSe>` com `infNFSe`), o mesmo que vem em `xml_retorno` da emissão. XML inválido lança `NfseNacionalException`.
- O cancelamento devolve o XML do **evento**, não o da nota. Para o PDF de uma nota cancelada, busque o XML na Sefin com `$service->xmlNfse($config, $chave)`, que devolve `null` quando a Sefin não responde.
- Requer `ext-gd`. Usa `dompdf/dompdf` e `chillerlan/php-qrcode`. A especificação campo a campo está em `docs/danfse.md`.

Testes: `composer install && vendor/bin/phpunit`. Usam certificado autoassinado gerado na hora; nunca versione certificado real.
