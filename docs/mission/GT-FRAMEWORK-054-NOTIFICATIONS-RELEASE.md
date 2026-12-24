# GT-FRAMEWORK-054-NOTIFICATIONS-RELEASE

> **Retomada**
> Feito e provado: tag `v0.1.0` (objeto `e6dfb7f…`) → `405af00`, Release publicada pelo workflow, Packagist indexado (source = dist = `405af00`), auto-update com webhook único, consumidor limpo e regressão publicada 11/11.
> Decisões fechadas: o SHA funcional publicado é o auditado `3fa3996`; entre ele e a tag mudaram só documentos.
> Bloqueio atual: nenhum.
> Próximo passo: nenhum nesta versão; correções futuras entram como 0.1.x.

Agente: Claudinho (Claude Code). Data: 24/12/2026. Etapas P3 e P4.

## Veredito

**NOTIFICATIONS v0.1.0 PUBLICADO E HOMOLOGADO NO PACKAGIST.**

## 1. Verificação inicial

- **P1 e P2:** a implementação GT-FRAMEWORK-047 e a auditoria GT-FRAMEWORK-050 foram aprovadas. A auditoria aprovou o commit funcional `3fa39968266782737489a18eb72ac49bc0ff106e` (CI 51608838352, 14/14). O HEAD do relatório 050, `e5948bc`, passou na CI 51609879164, também 14/14.
- **O que faltava, conferido em 24/12:** não havia tag nem Release, e o Packagist respondia 404 para o pacote. Não existia relatório da missão 054. Faltava, portanto, todo o P3/P4; nada já aprovado foi refeito.

## 2. Preflight

- **Local, PHP 8.5 no Windows:** `composer check` passou: `validate --strict`, lint integral, 146 testes com 687 asserções, PHPStan no nível máximo sem erros e audit online sem advisories. `examples/demo.php` passou nas 15 verificações, e `examples/worker.php` concluiu 2 jobs.
- **Commit de release `405af00`:** só altera o CHANGELOG (data 0.1.0), o SECURITY (versão suportada 0.1.x), o `llms.txt` (sem a palavra "candidate") e as notas `docs/RELEASE-NOTES-v0.1.0.md`.
- **Conteúdo funcional:** `git diff 3fa3996 405af00` sobre `composer.json`, `composer.lock`, `src`, `examples`, `tests`, `scripts`, configurações do PHPUnit e do PHPStan e `.gitattributes` não mostra nenhuma diferença. A conferência foi feita localmente e repetida pelo workflow.
- **Base do pacote:** licença MIT, `php >=8.1 <8.6`, só `gouveatech/core ^0.1.0` como dependência obrigatória e `export-ignore` para testes, CI, scripts e relatórios de missão.

## 3. GitHub

| Item | Valor |
|---|---|
| Tag anotada | `v0.1.0`, objeto `e6dfb7f5583bf12c7dfa895ab738f7bbeb162737`, tagger Angelo Gouvea |
| Alvo da tag | `405af00cae3f5f33ce8b0af7927069b42d5c273f` |
| Release | <https://github.com/gouveatech/notifications/releases/tag/v0.1.0>, estável, marcada como Latest, criada por `github-actions[bot]` às 20:12:54 UTC |
| Workflow de publicação | `.github/workflows/release.yml` (commit `1deff48`), run 51659375809. Usa `GITHUB_TOKEN`, sem PAT. Confere a tag anotada, o alvo e o conteúdo funcional contra `3fa3996`, gera o ZIP com `git archive` e publica uma única vez |
| ZIP | `gouveatech-notifications-v0.1.0.zip`, 127.040 bytes, SHA-256 `c7e49240ecac444bf3bfffd1e8c50babc97c83063b7260c11373200386ff5e77`, igual ao `.sha256` publicado |

A tag não foi movida e não houve force push. Nos pushes seguintes, o workflow de release termina com sucesso sem republicar (run 51660474108).

## 4. Packagist

- **Cadastro:** feito pela sessão do proprietário, já conectada ao GitHub, em <https://packagist.org/packages/gouveatech/notifications>. Repositório canônico: `https://github.com/gouveatech/notifications`. Nenhuma credencial ou token foi criado.
- **`v0.1.0`:** source = dist = `405af00`, o alvo da tag.
- **Dist:** zipball do GitHub com 127.326 bytes e SHA-256 `140fd04deb76f8a9179c4e98963580736e8b4db70536d02ef5c43c1ce7102fd5`.
- **Atualização automática:** a página mostra "This package is auto-updated.".
- **Webhook:** um único hook no repositório, `729432434`, ativo, JSON, apontando para `https://packagist.org/api/github`, criado no cadastro.
  - Entregas: ping às 20:12:11 UTC e push às 20:18:33 UTC, ambos bem-sucedidos.
  - O push de `f8bf3e2` atualizou o Packagist às 20:18:36 UTC, e o `dev-main` = `f8bf3e2` é igual ao `main` do GitHub.

## 5. Consumidor público

O teste usou um projeto descartável, sem `repositories`, alias nem `dev-main`, com o comando `composer require gouveatech/notifications:0.1.0`.

- **Dependências resolvidas:** `gouveatech/core v0.1.0` (`e03116a`), `gouveatech/notifications v0.1.0` (source/dist `405af00`) e `psr/container 2.0.2`.
- **Composer:** `validate --strict` passou e `audit --locked` não encontrou advisories.
- **Integridade:** o `vendor/gouveatech/notifications` (115 arquivos), o ZIP da Release e o dist do Packagist são idênticos, por `diff -r`, ao `git archive v0.1.0`.
- **Smoke com Core, a partir do `vendor`:** 9 verificações, com autoload padrão e com classmap autoritativo.
  - Esquema PDO SQLite instalado duas vezes sem erro (idempotente).
  - O `NotificationsServiceProvider` registra o dispatcher e o inbox no `gouveatech/core`.
  - A entrega in-app é aceita, e o reenvio é pulado pelo ledger.
  - O item fica gravado como texto puro.
  - Contagem de não lidas e leitura funcionam; o outro tenant não vê nada.
  - O acesso à caixa de outro usuário é recusado com `InboxAccessDeniedException`.
- **Integrações opcionais:** instaladas pelo Packagist: `mailer 0.1.1`, `webhook 0.1.1`, `queues 0.1.0`, `workers 0.1.0`, `i18n 0.1.0`, `multitenant 0.1.0`, `events 0.1.0`, `logging 0.1.0`, `psr/event-dispatcher` e `psr/log`. Audit sem advisories.
  - `vendor/gouveatech/notifications/examples/demo.php` passou nas 15 verificações: e-mail, webhook assinado, inbox, preferências, tenants, idempotência, fila com retry e i18n.
  - `examples/worker.php`, um processo Workers, concluiu 2 jobs.
  - Tudo passou nos dois modos de autoload.

## 6. Regressão distribuída e CI

O workflow `.github/workflows/published.yml` (commit `f8bf3e2`) instala o pacote pelo Packagist num consumidor limpo e confere que o `composer.lock` aponta para a tag. Em seguida confere que o `vendor` é igual ao `git archive` da tag e roda a suíte da própria tag com `--fail-on-skipped`.

| Run | Commit | Resultado |
|---|---|---|
| 51659145385, Notifications CI | `1deff48` | 14/14 |
| 51659375809, Stable release | `1deff48` | sucesso, Release publicada |
| 51660232901, Notifications CI | `f8bf3e2` | 14/14 |
| **51660233192, regressão publicada** | `f8bf3e2` | **11/11** |
| 51660474108, Stable release | `f8bf3e2` | sucesso, sem republicar |

- **Regressão publicada:** nos 10 jobs PHP 8.1–8.5 em Ubuntu e Windows, foram 146 testes e 687 asserções com autoload padrão, mais 146/687 com classmap autoritativo. No job com MySQL 8.4, PostgreSQL 17 e Redis 7.4 reais, foram 146/687 de unidade e processo e 26 testes com 628 asserções de integração. Nenhum teste foi pulado.
- **Antes do push, localmente:** a mesma suíte rodou contra o `vendor` do Packagist com 146/687 nos dois modos de autoload.
- **Code Audit e git-meta:** 0 achados em todos os commits e na tag; o job de Code Audit da CI também passou.

## 7. As seis evidências obrigatórias (GT-FRAMEWORK-055)

| Evidência | Prova |
|---|---|
| 1. Cadastro no Packagist | `gouveatech/notifications` → `https://github.com/gouveatech/notifications` |
| 2. Indexação da versão | `v0.1.0`, source = dist = `405af00` = alvo da tag |
| 3. Atualização automática | "This package is auto-updated." |
| 4. Webhook funcional | hook único `729432434`, ativo; ping e push bem-sucedidos; `dev-main` = `main` = `f8bf3e2` |
| 5. Instalação pública | `composer require gouveatech/notifications:0.1.0` em consumidor limpo |
| 6. Integridade | `vendor`, ZIP da Release e dist do Packagist = `git archive v0.1.0` |

## 8. Limitações

- **Garantia de entrega:** nunca é exactly once. Uma entrega incerta não é reenviada automaticamente, e "e-mail aceito" quer dizer aceito pelo servidor SMTP. Não há outbox transacional.
- **Fila:** produtores e workers precisam da mesma chave HMAC de pelo menos 32 bytes.
- **Escopo dos testes:** SMTP e HTTP foram testados com receptores locais sintéticos, e os serviços MySQL, PostgreSQL e Redis só na CI.
- **Permissões:** não verifiquei o proprietário NTFS dos arquivos. O processo roda como `User`, e nenhuma ACL foi alterada.

## 9. Commits

| Commit | Conteúdo |
|---|---|
| `405af00` | documentos de release (alvo da tag) |
| `1deff48` | workflow de publicação |
| `f8bf3e2` | workflow de regressão publicada |
| este relatório | relatório da missão |

Não houve alteração de produção, de código funcional nem de outros pacotes.
