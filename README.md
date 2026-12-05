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
