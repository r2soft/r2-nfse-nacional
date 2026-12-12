# Esquemas XSD oficiais da NFS-e Nacional

São cópias dos pacotes publicados no Portal Nacional da NFS-e (https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica). Os testes validam com eles a DPS e o pedido de cancelamento gerados pelo pacote.

| Pasta | Pacote oficial | Publicado | sha256 do zip | Baixado em |
|---|---|---|---|---|
| `./` (1.01) | `documentacao-atual/esquemas-xsd-v1.01-20260209.zip` | 09/02/2026 | `e7935cbd9470527c6cc32984c1b2263e614183bf0139ce2733eaaed2de9a8072` | 12/12/2026 |
| `1.02/` | `documentacao-atual/esquemas-xsd-v1.02-20261208.zip`, idêntico a `producao-restrita/esquemas-xsd-producao-restrita-20261208.zip` | 08/12/2026 | `1674752917cda3f7d7ba318c4550e2dd9a1c5af93009680f24f42616db4529e3` | 12/12/2026 |

O leiaute 1.02 é o da Nota Técnica SE/CGNFS-e 009, v1.02, de 23/10/2026 (`rtc/nt-009-se-cgnfse-v1-02.pdf`). Pelo "Cronograma das Releases da NT 009", a Release 3 entrou na produção restrita em 07/12/2026 e na produção em 08/12/2026.

## Alteração nas cópias

A única alteração é no tipo `TSerieDPS` do `tiposSimples_v1.01.xsd` oficial. O padrão oficial é `^0{0,4}\d{1,5}$`, e na regex do XSD `^` e `$` são caracteres literais, então o libxml recusa qualquer série. A cópia usa `0{0,4}\d{1,5}`, que tem o mesmo significado, porque a regex do XSD já é ancorada. O 1.02 oficial não tem esse problema e está sem alteração.
