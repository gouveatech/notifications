# GT-FRAMEWORK-047-NOTIFICATIONS — Implementação do GouveaTech Notifications 0.1.0 (P1)

> **Retomada**
> Feito e provado: correção documental do Queues (`7a50d08`, CI verde, tag e Release intactas); candidato `gouveatech/notifications` 0.1.0 no `main`, SHA funcional `54d51b9`, CI 51580956011 verde em 14 de 14 jobs (PHP 8.1–8.5 em Ubuntu e Windows, MySQL 8.4, PostgreSQL 17 e Redis 7.4 reais, consumidor limpo, Code Audit e git-meta).
> Decisões fechadas: único `require` é o `gouveatech/core`; um registro de entregas (ledger) compartilhado, com transições por comando SQL condicional único; entrega aceita nunca é reenviada e envio interrompido vira `uncertain`, sem repetição; resultado incerto vai para dead letter e nunca entra em retry automático; não há outbox.
> Bloqueio: nenhum.
> Próximo passo: auditoria independente P2. Sem tag, Release ou Packagist nesta missão.

- **Agente:** Claudinho (Claude Code).
- **Repositório:** https://github.com/gouveatech/notifications (`C:\xampp\htdocs\gouveatech\notifications`).
- **Commits:**
  - `ca1b12f`: implementação.
  - `dfe2f69`: correção da verificação assíncrona do exemplo.
  - `34afcd0`: primeira versão deste relatório.
  - `54d51b9`: o exemplo do worker passa a soltar todas as conexões antes de apagar o banco. É o **SHA funcional** `54d51b9280aa6c009ff70d69d39f6cd83ab308b3`.
  - O commit desta atualização do relatório.
- **Veredito do P1:** candidato funcional pronto para a auditoria independente.

## 1. Correção documental preliminar do Queues (seção 1 da missão)

- **Arquivo e mudança:** em `queues/CHANGELOG.md` foi removida só a frase "No Git tag, GitHub Release or Packagist registration has been created.". A linha agora termina em "…and on Packagist.", o que preserva a informação correta sobre a publicação da v0.1.0. Nenhum código foi alterado.
- **Commit:** `7a50d08` ("docs(changelog): drop the obsolete pre-release sentence from 0.1.0"). Code Audit e git-meta sem achados. Push no `main`: `7a50d089f17624ed2e0cf41de2201776f5183ce2`.
- **CI:**
  - Run 51570389454, tentativa 1: 11 de 12 jobs aprovados. O job PHP 8.5/Ubuntu falhou na **instalação de dependências**: o `codeload.github.com` respondeu HTTP 429 ao baixar o `phpstan/phpstan`. É limitação de taxa da plataforma, não defeito.
  - Reexecutei só esse job. A tentativa 2 aprovou: CI 12 de 12.
  - A regressão do pacote publicado (run 51570389604) também passou.
- **Tag e Release preservadas:** a tag `v0.1.0` continua com o objeto `82297eb` e o alvo `55edf7a`. A Release v0.1.0 mantém o ZIP e o SHA256 de 23/12 (`updated_at` 2026-12-23T18:01:15Z).
- **Workflow "Stable release":** ele rodou após a CI verde (run 51577730828). Só confere a tag existente e não a alterou. Nenhuma versão nova foi criada.

## 2. Arquitetura

Detalhes em [docs/ARCHITECTURE.md](../ARCHITECTURE.md). Uma notificação vira entregas, uma por destinatário × canal, com ID determinístico (`DeliveryId::for()`, sha256 do tenant, da notificação, do destinatário e do canal).

| Camada | Conteúdo |
|---|---|
| Valores imutáveis | `Notification`, `NotificationRecipient`, `NotificationMessage`, `TenantRef`, `NotificationKind` (transacional/opcional), `NotificationPriority`, `ChannelOutcome`, `NotificationResult`, `NotificationReport`, `DeliveryStatus` |
| Contratos (`src/Contract`) | `NotificationChannelInterface`, `NotificationTemplateInterface`, `NotificationPreferencesInterface`, `PreferenceStoreInterface`, `DeliveryLedgerInterface`, `InAppStoreInterface`, `NotificationObserverInterface`, `TenantGuardInterface`, `ClockInterface` |
| Núcleo | `NotificationDispatcher` (síncrono), `NotificationDeliverer` (roteamento, preferências, template, ledger, eventos, guarda de tenant), `Routing/NotificationRouter`, `ChannelRegistry`, `Template/TemplateRegistry` |
| Canais | `Channel/Mail/MailChannel` (Mailer), `Channel/InApp/InAppChannel`, `Channel/Webhook/WebhookChannel` (Webhook + `DestinationPolicy`), contrato de canal próprio |
| Caixa in-app | `Inbox` (serviço com ator e política), `OwnerOnlyPolicy`, `InboxQuery` (paginação por cursor), `InMemoryInAppStore`, `PdoInAppStore` |
| Preferências | `RecipientPreferences`, `InMemoryPreferenceStore`, `PdoPreferenceStore` (regras por tenant, destinatário, categoria e canal; padrão do tenant; idioma preferido) |
| Templates | `PlaceholderTemplate` (sem lógica, uma passada, escape por contexto), `LocalizedTemplate`, `Security/ActionLinkPolicy` |
| Persistência | `Persistence/PdoNotificationSchema` (instalação explícita e idempotente), `Persistence/Dialect` (SQLite, MySQL, PostgreSQL), `Ledger/PdoDeliveryLedger`, `Ledger/InMemoryDeliveryLedger` |
| Assíncrono | `Integration/Queues`: `NotificationQueue`, `DeliverNotificationHandler`, `NotificationEnvelope` (versão 1) e exceções que mapeiam o resultado para retry ou dead letter |
| Integrações opcionais | Multitenant (`ScopeTenantGuard`, `TenantRefs`), i18n (`TranslatorTemplate`), Events (PSR-14), Logging (PSR-3), Core (`NotificationsServiceProvider`) |

O pacote não tem estado global mutável: tudo é injetado pelo construtor e o relógio é injetável.

### Registro de entregas (ledger)

Cada linha do ledger está num destes estados: `sending` (com token aleatório e validade), `accepted`, `failed` ou `uncertain`. O pedido de reserva (*claim*) devolve um destes resultados:

- `CLAIMED`: entrega nova ou com falha confirmada anterior. Envia.
- `ALREADY_ACCEPTED`: já entregue. Pula com `already_delivered`.
- `BUSY`: outro processo tem a reserva viva. Pula com `in_progress`; na fila, vira retry.
- `INTERRUPTED`: uma reserva expirou em `sending`. Registra `uncertain`/`interrupted` **sem enviar**.
- `UNCERTAIN`: entrega já registrada como incerta. Só volta a ser enviada após `reopen()`.

Toda transição é um único comando condicional:

- inserção, se a linha não existe: `ON CONFLICT DO NOTHING` (no MySQL, `ON DUPLICATE KEY UPDATE`);
- compare-and-set sobre o token, nas demais transições.

Deadlocks e bloqueios temporários têm retry limitado.

### Mapeamento da fila

Cada entrega é uma mensagem do Queues:

- handler `notifications.deliver`, fila `notifications`;
- chave de idempotência `gtn-<delivery id>`;
- `TenantIdentity` do tenant e prioridade 0, 3, 6 ou 9.

O payload leva só os dados da notificação, o destinatário e o canal. Não leva conteúdo renderizado, credenciais, closures nem objetos.

O handler recalcula o ID da entrega e recusa divergência, confere o tenant do job e então traduz o resultado:

| Resultado | Efeito na fila |
|---|---|
| Aceito ou pulado | Job concluído |
| Ocupado (`in_progress`) | `DeliveryDeferredException`: retry |
| Falha retentável | `RetryableDeliveryException`: retry só desse canal |
| Falha permanente, payload inválido ou tenant divergente | `PermanentDeliveryException`: dead letter |
| Incerto | `UncertainDeliveryException`: dead letter (ou concluído, com `uncertainToDeadLetter: false`) |

## 3. Contratos públicos

Os contratos e valores estão listados na tabela da seção 2. Garantias declaradas, que estão no README e no SECURITY:

- nunca exactly-once;
- entrega aceita não é reenviada;
- envio interrompido não é repetido;
- só falha confirmada retentável entra em retry;
- não é outbox: a fila deve ser chamada após o commit da transação da aplicação;
- e-mail "aceito" significa aceito pelo SMTP, nunca leitura confirmada.

Limites:

- 100 destinatários por envio (configurável até 1000);
- dados de até 32 KiB, profundidade 16, 2000 nós;
- assunto de até 200 caracteres, texto de até 64 KiB, HTML de até 256 KiB;
- página da caixa de até 100 itens.

## 4. Dependências

O `require` tem só `php >=8.1 <8.6` e `gouveatech/core ^0.1.0`. O consumidor limpo instala `gouveatech/core`, `gouveatech/notifications` e `psr/container`.

Integrações opcionais (`require-dev` e `suggest`), todas públicas e estáveis:

| Pacote | Versão | Referência no lock |
|---|---|---|
| mailer | ^0.1.1 | `83f9e95` |
| webhook | ^0.1.1 | `d93d5c1` |
| queues | ^0.1.0 | `55edf7a` |
| workers | ^0.1.0 | `3f75a78` |
| i18n | ^0.1.0 | `07a7b94` |
| logging | ^0.1.0 | `3fecedc` |
| events | ^0.1.0 | `a520c1a` |
| multitenant | ^0.1.0 | `d411644` |
| core | v0.1.0 | `e03116a` |

Além desses, `psr/log ^3.0` e `psr/event-dispatcher ^1.0`.

Contratos consultados e não adotados como dependência:

- **DataLayer e Persistence:** os stores usam PDO direto, como o `PdoQueueDriver` do Queues. A integração com `afterCommit` fica documentada como padrão de uso: enfileirar após o commit.
- **HTTP Client:** o transporte HTTP é o `CurlWebhookTransport` do Webhook, que já aplica a política anti-SSRF.

Não há dependência do Scheduler nem ciclo de dependências: nenhum desses pacotes depende do Notifications. Nenhum pacote publicado foi alterado, exceto a frase do CHANGELOG do Queues.

## 5. Decisões técnicas

1. **Ledger em vez de "exactly-once".** Diante de uma reserva expirada em `sending`, o sistema escolhe a incerteza em vez da duplicidade. O preço é que essas entregas exigem decisão humana: `reopen()` seguido de `retryFailed()`.
2. **Uma mensagem de fila por destinatário × canal.** O retry é por canal: falha do push não reenvia o chat. O roteamento roda no produtor, para devolver os pulos na hora. As preferências são conferidas de novo no momento da entrega.
3. **Transacionais ignoram preferências**, e as opcionais as respeitam. A resolução vai da regra mais específica (categoria + canal) à mais geral, primeiro do destinatário e depois do padrão do tenant (destinatário `*`).
4. **Templates sem lógica.** A substituição é de uma passada, com escape HTML, `rawurlencode` no link de ação e recusa de CR/LF no assunto. O link de ação aceita só caminho relativo ou origem exata permitida. Os itens in-app guardam só texto.
5. **Endpoints de webhook resolvidos pela aplicação, por tenant.** O destinatário leva só uma chave, nunca uma URL. O ID do evento é o ID da entrega, para o receptor deduplicar.
6. **DDL só por `PdoNotificationSchema::install()`.** Os stores nunca criam tabelas: tabela ausente gera `StoreException`. Os prefixos são validados.
7. **Eventos, logs, exceções e linhas do ledger** carregam só IDs e códigos de motivo.

## 6. Testes e asserções

| Suíte | Resultado |
|---|---|
| Unit e Process (`composer run test`), local, Windows, PHP 8.5.13 | **136 testes, 663 asserções** |
| Mesma suíte na CI | 136 testes e 663 asserções em cada um dos 10 jobs da matriz |
| Integração com serviços reais (`composer run test:integration`, CI, PHP 8.5.14) | **25 testes, 619 asserções** |
| `examples/demo.php` | 15 verificações |
| `examples/worker.php` | 2 jobs concluídos pelo Workers, 2 itens na caixa |

A cobertura inclui:

- valores e limites;
- templates: injeção, XSS, links perigosos, CR/LF;
- despacho síncrono, preferências, idempotência e guarda de tenant;
- stores em memória e SQLite, com o mesmo contrato;
- canais:
  - SMTP, com mapeamento de NotSent e Uncertain;
  - in-app;
  - webhook, com assinatura verificada e 11 destinos SSRF hostis com DNS falso;
  - segredo não serializável;
- fila: retry por canal, dead letter, recuperação pela dead letter, payloads adulterados, reserva ocupada, ausência de conteúdo na mensagem;
- integrações: i18n, logging sem conteúdo privado, eventos e provider do Core.

Nenhum teste foi pulado: as configurações usam `failOnSkipped`, e a suíte de integração falha quando falta um serviço.

## 7. Evidências reais (processos e serviços)

As provas com processos reais (`tests/Support/ProcessScenarios.php`) rodam no SQLite em Ubuntu e Windows e, na CI, em MySQL 8.4, PostgreSQL 17 e em fila Redis 7.4 com stores PostgreSQL. A infraestrutura de cada prova:

- servidor SMTP local de teste (`tests/Fixtures/smtp-sink.php`): grava cada mensagem e nunca repassa;
- receptor HTTP local (`php -S` com `tests/Fixtures/webhook-receiver.php`): verifica a assinatura;
- processos do Workers 0.1.0 publicado (`tests/Fixtures/worker.php`).

Tudo roda em 127.0.0.1, com dados sintéticos.

1. **Dois workers concorrentes, 32 mensagens.** A carga são 11 e-mails, 9 webhooks e 11 itens in-app do tenant 1, mais 1 item do tenant 2.
   - Mensagens: 28 concluídas, 4 em dead letter (e-mail 550, e-mail que esgotou as tentativas após 451, sessão SMTP derrubada e webhook 400) e 3 retries (dois 451 e um 503).
   - E-mail: exatamente 8 mensagens SMTP, com IDs de entrega distintos.
   - Webhook: 8 respostas 2xx com IDs distintos, todas as requisições com assinatura válida, `/flaky` com 503 seguido de 200.
   - Ledger: aceito, `smtp_rejected`, `http_400`, `smtp_temporary` ou `uncertain:smtp_uncertain`, conforme o caso.
   - Caixa in-app isolada por tenant.
2. **Worker morto em pleno envio** (TerminateProcess no Windows, SIGKILL no Ubuntu).
   - O ledger fica em `sending`.
   - Um novo worker 400 s depois (relógio deslocado) recupera o lease expirado do Queues, recebe `INTERRUPTED` e registra `uncertain`/`interrupted`.
   - A mensagem vai para a dead letter, e o canal foi chamado **uma única vez**.
3. **Disputa entre seis processos pela mesma entrega:** exatamente um `CLAIMED` e cinco `BUSY`.
4. **Contrato dos stores** em MySQL 8.4 e PostgreSQL 17 reais, com a migração aplicada duas vezes (idempotência).

## 8. Qualidade e CI

Local (Windows, PHP 8.5.13):

- `composer validate --strict`;
- lint de 135 arquivos;
- PHPStan nível max sem baseline e sem ignores (src, tests, examples), sem erros;
- `composer audit` sem avisos;
- Code Audit (153 arquivos) e git-meta, sem achados;
- consumidor limpo (`scripts/consumer-check.php`), aprovado com autoload padrão e autoritativo. O script instala o arquivo do `git archive`, confere o conjunto distribuído e as dependências mínimas, roda o smoke sem integrações, instala as integrações opcionais, roda `composer audit` e executa os dois exemplos a partir do pacote instalado.

CI:

| Commit | Run | Resultado |
|---|---|---|
| `ca1b12f` | 51577928256 | Falhou. Causas: (a) defeito em `examples/demo.php`, que comparava os status da fila numa ordem não garantida (mensagens de mesma prioridade e instante são reservadas pelo `message_id` aleatório), corrigido em `dfe2f69`; (b) HTTP 429 do `codeload.github.com` na instalação em PHP 8.3 e 8.4 no Ubuntu (infraestrutura). Os testes passaram em todos os jobs que chegaram a executá-los, inclusive a integração real. |
| `dfe2f69` | 51579265251 | 14 de 14 aprovados. |
| `34afcd0` | — | Só o relatório. |
| `54d51b9` | **51580956011** | **14 de 14 aprovados**: PHP 8.1–8.5 × Ubuntu e Windows; MySQL 8.4, PostgreSQL 17 e Redis 7.4 reais; consumidor limpo em Ubuntu e Windows; Code Audit e git-meta. Na tentativa 1, o job PHP 8.2/Ubuntu falhou na instalação por HTTP 429 do `codeload.github.com` (infraestrutura); reexecutado só esse job, a tentativa 2 aprovou. |

Defeito adicional encontrado e corrigido em `54d51b9`: no Windows, o `examples/worker.php` deixava o arquivo SQLite no diretório temporário, porque o resolver ainda guardava a conexão PDO. O exemplo agora solta todas as referências e chama `gc_collect_cycles()` antes de apagar o banco, e avisa se a remoção falhar. Os testes de processo fazem o mesmo antes de apagar o diretório. A suíte repassou localmente com 136 testes e 663 asserções, sem sobra de temporários.

## 9. Limitações reais

- **Sem exactly-once:**
  - um provedor que agiu mas reportou erro pode gerar duplicidade, sem como detectar;
  - os receptores devem deduplicar pelo ID da entrega, que vai no evento do webhook e no cabeçalho `X-GT-Delivery-Id`;
  - envios interrompidos ficam `uncertain` até decisão humana.
- **Sem outbox transacional (fora do escopo):** uma queda entre o commit da aplicação e o enfileiramento perde a notificação.
- **E-mail:** "aceito" é aceite do servidor SMTP. Não há confirmação de entrega na caixa nem de leitura.
- **`claimSeconds`:** deve ser maior que o pior tempo de envio de um canal; o padrão é 300 s.
- **`markAllRead()`** não emite um evento por item, para não gerar eventos em massa.
- **Ambiente de teste:** MySQL, PostgreSQL e Redis foram provados só na CI, por regra de não criar bancos ou instâncias locais. Localmente rodaram SQLite, processos e consumidor no Windows.
- **Proprietário NTFS:** o processo roda como `User`. O proprietário NTFS dos arquivos criados em `C:\xampp\htdocs\gouveatech\notifications` não foi verificado. Nenhuma ACL foi alterada.

## 10. Escopo respeitado

Não foram implementados WhatsApp, SMS, push de terceiros, campanhas ou disparos em massa, painel administrativo, editor visual, outbox nem orquestração distribuída. Também não foram feitos:

- alteração de pacotes publicados (exceto a frase do CHANGELOG do Queues);
- alteração de produção;
- tag, GitHub Release ou cadastro no Packagist.

## 11. Arquivos

O repositório novo tem:

- `src/`: 100 arquivos;
- `tests/`: Unit, Process, Integration, Support e Fixtures, 32 arquivos;
- `examples/`: `demo.php` e `worker.php`;
- `scripts/`: `lint.php` e `consumer-check.php`;
- `.github/workflows/ci.yml`;
- documentação: README, LICENSE (MIT), CHANGELOG, SECURITY, CONTRIBUTING, `llms.txt`, `docs/ARCHITECTURE.md`, `docs/THREAT-MODEL.md`, `docs/ai/README.md` e este relatório.

No Queues, só o `CHANGELOG.md` mudou.
