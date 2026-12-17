# r2soft/nfse-nacional

Emissão de NFS-e pelo padrão nacional (API Sefin Nacional): DPS 1.01 ou 1.02 assinada (XMLDSig RSA-SHA256), enviada com mTLS usando o certificado A1 da empresa.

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
- Esquema da reforma tributária, só no leiaute 1.01: se a Sefin recusar com E1235 pedindo `finNFSe`, a DPS é reenviada uma vez na forma da NT 009, ainda com `versao="1.01"` (com `finNFSe`; o Simples sem IBS/CBS vai sem `cNBS`). No 1.02 a forma já é essa e não há reenvio.
- Regimes: Simples Nacional ME/EPP (`optante_simples_nacional` = 1), sem retenção, e não optante (= 2). MEI lança `NfseNacionalException`.
- Simples com IBS/CBS: `ibscbs_cst`, `ibscbs_cclasstrib` e `ibscbs_cindop` juntos ligam o grupo (exige `numero_nbs`). Sem os três, o XML é o mesmo de antes. No leiaute da NT 009, `ibscbs_cativsn` (2 dígitos) e `ibscbs_regime_sn` (1, 2 ou 3) vão juntos quando a atividade estiver preenchida.
- Não optante: `numero_nbs`, `ibscbs_cst`, `ibscbs_cclasstrib` e `ibscbs_cindop` são obrigatórios. `ibscbs_tpoper` (1, 4 ou 5) é obrigatório nos subitens 10.05 e 17.12. `imovel` é obrigatório quando o `cIndOp` é de operação com imóvel.
- Retenções (só não optante): `iss_retido` (bool; também aceita 1 = sim e 2 = não, como no Megasoft), `valor_irrf` e `valor_csll` (número com ponto decimal).
- `ambiente`: `prod` usa sefin.nfse.gov.br; qualquer outro valor usa a produção restrita.
- `leiaute` (config, opcional): `'1.01'` ou `'1.02'`. Sem ele, o padrão é 1.01 em qualquer ambiente, como na 1.5. Veja "Novidades da 1.6".
- `reenvio_leiaute_1_02` (config, opcional, `true` liga): rede de segurança da virada para o 1.02. Fica desligada por padrão. Veja "Novidades da 1.6".
- Link público da nota: `https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave={chave}`.

## Locação de imóvel (NT SE/CGNFS-e 009 v1.02, opcional)

A locação, cessão onerosa ou arrendamento de imóvel (subitem 99.03) entra pela chave nova `locacao`. Ela só é aceita no leiaute 1.02 e com um `ibscbs_cindop` de operação com imóvel (ex.: 020101). Sem a chave, ou com `null`, `''` ou `[]`, a DPS sai igual à da v1.6.1. O teste `RegressaoDpsV161Test` compara 258 casos byte a byte.

```php
$dadosRps = [
    // ... campos de sempre; não optante (2) ou Simples com IBS/CBS
    'item_lista_servico' => '99.03.01',
    'numero_nbs'         => '1.1002.20.00',   // 1.1002.10.00 residencial, 1.1002.20.00 não residencial
    'ibscbs_cst'         => '200',            // 200/200027; contrato no regime opcional do art. 487: 221/221001
    'ibscbs_cclasstrib'  => '200027',
    'ibscbs_cindop'      => '020101',
    'valor_servicos'     => '',               // opcional: se vier, tem de bater com o cálculo abaixo
    'locacao' => [
        'cod_municipio'                 => '2304400',    // IBGE do imóvel
        'percentual_copropriedade'      => 100,          // padrão 100 (um só locador)
        'valor_total'                   => 6160.00,      // vTotOper, sem descontar a parte do coproprietário
        'desconto_incondicionado_total' => null,         // opcional
        'desconto_condicionado_total'   => null,         // opcional
        'vencimento_original'           => '2027-03-05', // opcional, AAAA-MM-DD
        'unidades' => [[                                 // 0 a 99
            'inscricao' => '1234567',                    // opcional
            'cib'       => '',                           // CIB (8 caracteres) OU o endereço abaixo, nunca os dois
            'cep' => '60165121', 'logradouro' => 'Avenida Santos Dumont', 'numero' => '1500',
            'complemento' => 'Sala 101', 'bairro' => 'Aldeota',
            'ajustes' => [                               // 0 a 10 por unidade (limite do XSD)
                ['tipo' => '01', 'valor' => 300.00],     // 01 tributos (IPTU)
                ['tipo' => '03', 'valor' => 800.00],     // 03 condomínio
            ],
        ]],
    ],
];
```

- `vServ` é `percentual_copropriedade` × `valor_total`, arredondado meio para cima. Os descontos totais viram `vDescIncond` e `vDescCond` pela mesma regra.
- Tipos de ajuste:
  - 01 tributos, 02 emolumentos e 03 condomínio: só com a NBS 1.1002.10.00 ou 1.1002.20.00;
  - 04 redutor social: só com a NBS 1.1002.10.00;
  - 99 outras parcelas: exige `descricao`.

  A soma dos ajustes não pode passar de `valor_total`.
- O ajuste 04 (redutor social) é o valor efetivamente usado na base de cálculo: a NT 009 fala em "valor monetário utilizado", e não no redutor cheio do mês. Quem chama limita o redutor a `valor_total` menos os outros ajustes da unidade. Exemplo: aluguel residencial de R$ 500,00 com redutor de cerca de R$ 651,00 → ajuste 04 = 500,00. Com o redutor cheio, a regra da soma dos ajustes recusa a nota.
- Cada desconto total, e também a soma dos dois, não pode passar de `valor_total`.
- Na unidade com `cib`, nenhum campo de endereço (`cep`, `logradouro`, `numero`, `complemento`, `bairro`) pode vir preenchido: o esquema aceita o CIB ou o endereço.
- Valores com mais de duas casas decimais são arredondados a centavos, meio para cima (`300.125` vira `300.13`).
- A locação não leva `ibscbs_tpoper` (NT 009, item 2.20) nem o `imovel` da corretagem.
- `tribISSQN` sai 4 (não incidência), porque o subitem 99 não tem ISSQN. A chave opcional `iss_tributacao` (`1` ou `4`, em qualquer DPS) troca o valor. Sem ela, os outros serviços continuam com 1.

## Novidades da 1.6: leiaute DPS 1.02 (compatível com 1.5)

A NT SE/CGNFS-e 009 (Release 3) trouxe o leiaute 1.02. Pelo cronograma oficial, ele entrou na produção restrita em 07/12/2026 e na produção em 08/12/2026. Desde então a produção restrita recusa `versao="1.01"` com E1235 (`TVerNFSe`). A produção ainda aceita 1.01.

**Nada muda para quem já usa o pacote.** Com a config de hoje (sem `leiaute` nem `reenvio_leiaute_1_02`), a 1.6 gera o mesmo resultado que a 1.5.0, byte a byte. Isso vale para o XML da DPS e do cancelamento, para os retornos e as requisições de emitir, consultar, cancelar, situacaoCancelamento e xmlNfse, para as mensagens e para os dados do DANFSe. O `tests/Regressao/RegressaoV150Test` prova isso contra a saída gravada da tag v1.5.0. As assinaturas públicas também continuam as mesmas; os parâmetros novos são opcionais e ficam no fim.

- **Padrão:** 1.01 em qualquer ambiente, como na 1.5.
- **Usar o 1.02:** `$config['leiaute'] = '1.02'`, obrigatório na produção restrita desde 07/12/2026, e na produção quando a Sefin exigir.
- **O que o 1.02 gera:**
  - `versao="1.02"`;
  - `finNFSe` = 0 e `indDest` = 0 sempre em `infDPS`;
  - `CST` e `cClassTrib` em `IBSCBS/valores/trib`;
  - `cNBS` antes de `xDescServ`;
  - imóvel com `cMun` e `gUnidImob`.
- **Campos do Simples da NT 009** (`regApIBSCBSSN` e `cAtvSN`, item 2.4): ficam **fora** do 1.02, porque o XSD oficial de 08/12/2026 ainda não os tem. Eles chegam na Release 4, prevista para 24/12/2026. `ibscbs_cativsn` e `ibscbs_regime_sn` continuam aceitos e só saem no reenvio RTC do 1.01.
- **Rede de segurança da virada (opcional, desligada por padrão):** com `$config['reenvio_leiaute_1_02'] = true` e o leiaute 1.01, uma recusa E1235 no atributo `versao` (tipo `TVerNFSe`) faz o pacote reenviar a DPS uma vez em 1.02, com o mesmo Id, número e série. A recusa de esquema não gera nota, então o reenvio não duplica nem consome número. Outros E1235 (de campo, sem relação com a versão) não disparam o reenvio. Só `true` liga a opção: `'1'`, `1` ou `'sim'` não ligam. Para registrar o reenvio, passe o terceiro argumento do construtor, `new NfseNacionalService(null, null, fn (string $msg, array $ctx) => Log::warning($msg, $ctx))`. O contexto leva só evento, ambiente, de, para e código, sem CPF/CNPJ, número, chave ou XML.
- **Cancelamento (evento 101101):** usa o leiaute da config (`pedRegEvento versao="1.02"` com `leiaute` 1.02; sem ele, 1.01).
- **DANFSe:** lê `dest`, `indDest` e `finNFSe` nos dois lugares (dentro de `IBSCBS` no 1.01, em `infDPS` no 1.02).
- **Testes:** a DPS e o cancelamento, assinados, são validados contra os XSD oficiais 1.01 e 1.02 (`tests/fixtures/xsd`, com a origem, a data e o sha256 dos pacotes). A regressão contra a v1.5.0 está em `tests/Regressao`; para gravar de novo a referência, veja `tests/Regressao/gerar-saida.php`.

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

- `motivo_codigo`: 1 (Erro na Emissão), 2 (Serviço não Prestado) ou 9 (Outros). Envia o evento 101101 (`pedRegEvento` no leiaute da config `leiaute`; sem ele, 1.01) assinado.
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
