# GT-FRAMEWORK-050-NOTIFICATIONS-AUDIT — Auditoria independente (P2)

> **Retomada**
> Feito e provado: auditoria adversarial concluída; correções em `aac3df7` e `3fa3996`; CI 51608838352 verde, 14/14, incluindo MySQL 8.4, PostgreSQL 17 e Redis 7.4.
> Decisões fechadas: envelope da fila assinado em HMAC v2; payloads v1 sem assinatura são rejeitados; entrega incerta não é reenviada automaticamente e não há promessa de exactly-once.
> Bloqueio atual: nenhum.
> Próximo passo: candidato 0.1.0 aprovado para seguir ao processo de release; esta missão não cria tag, Release nem cadastro Packagist.

## 1. Resultado

**Veredito: APROVADO PARA RELEASE.**

Foram reproduzidos e corrigidos defeitos no conteúdo autenticado da fila, no limite de profundidade do payload, na detecção de inserção idempotente sob `PDO::MYSQL_ATTR_FOUND_ROWS` e na própria regressão MySQL para PHP 8.5. As correções passaram nos testes locais e na CI integral. Nenhum pacote dependente publicado foi alterado.

| Referência | SHA ou CI |
|---|---|
| SHA funcional aprovado no P1 | `54d51b9280aa6c009ff70d69d39f6cd83ab308b3` |
| HEAD do relatório P1 | `fc5e7822a4b4771ab3958f303c25cb2c09b3576e` |
| CI funcional e CI final do P1 | `51580956011` e `51582449227`, ambos 14/14 |
| Correções adversariais de código | `aac3df759547f0eabbad184ab524e4f061c07672` |
| Correção de compatibilidade da regressão MySQL | `3fa39968266782737489a18eb72ac49bc0ff106e` |
| CI de auditoria final | `51608838352`, 14/14, conclusão `success` |

O SHA funcional P1 permanece a referência para a implementação auditada. As correções feitas antes da publicação compõem a fonte final do candidato 0.1.0 nos commits `aac3df7` e `3fa3996`; ainda não há tag nem contrato publicado para esta versão.

## 2. Achados reproduzidos e correções

### 2.1 Campos de fila alteráveis sem invalidar `DeliveryId`

**Reprodução:** a fila foi tratada como entrada não confiável, conforme o threat model. Antes da correção, a reconstrução direta de um `NotificationEnvelope` permitia alterar `recipient.routes.chat` e `notification.data.order`, mantendo o mesmo `DeliveryId`. A rota adulterada, por exemplo, resultava em `room-attacker`; o canal poderia receber dados alterados sem que a identidade determinística da entrega detectasse a alteração.

**Correção:** o envelope agora usa versão 2 assinada por HMAC-SHA256 com separação de domínio e chave de ao menos 32 bytes. O contrato `NotificationEnvelopeAuthenticatorInterface` e `HmacNotificationEnvelopeAuthenticator` autenticam os campos completos do envelope. O produtor assina e o handler verifica antes de entregar. Notificação e destinatário são transportados como strings JSON dentro do envelope para evitar que a estrutura de dados legítima exceda o limite de aninhamento do Queues. O limite de tamanho é verificado antes da reconstrução. A classe de autenticação não revela a chave em `var_dump` e recusa serialização.

**Regressões:** alterações de rota, dados, tipo de política e combinação destinatário/canal; versão, assinatura, chave e formato inválidos; ordenação das chaves JSON; preservação de dados válidos profundos; nenhum envio quando a assinatura falha. Mensagens antigas v1 sem assinatura são rejeitadas como inválidas/dead letter.

### 2.2 Dados válidos excediam a profundidade suportada pela fila

**Reprodução:** um objeto no limite de profundidade aceito por Notifications passava sua validação local, mas falhava quando encapsulado em vários níveis da mensagem Queues.

**Correção:** o payload da notificação e do destinatário é serializado em JSON como campos escalares autenticados do envelope v2, reduzindo a profundidade estrutural vista pelo driver da fila sem ampliar os limites públicos de entrada.

**Regressão:** a integração confirma que dados válidos no limite continuam atravessando produtor, fila e handler; dados acima dos limites continuam recusados.

### 2.3 Resultado ambíguo de `INSERT` no ledger MySQL com `FOUND_ROWS`

**Reprodução:** com `PDO::MYSQL_ATTR_FOUND_ROWS=true`, um `INSERT ... ON DUPLICATE KEY UPDATE id=id` pode reportar `rowCount() === 1` para uma linha já existente. A implementação anterior podia confundir uma duplicata com uma reserva recém-criada e devolver `CLAIMED` a um segundo remetente.

**Correção:** o ledger não usa `rowCount()` para decidir propriedade. Depois da inserção, compara o token aleatório recém-gerado com o token persistido; uma duplicata não obtém a posse da entrega.

**Regressão real em MySQL 8.4:** a primeira reserva retorna `CLAIMED`, a duplicada `BUSY` sem token e sem incremento de tentativas; após `finish(... accepted ...)`, a tentativa seguinte retorna `ALREADY_ACCEPTED`.

### 2.4 `rowCount()` não identificava com segurança duplicatas no store in-app

**Reprodução:** o retorno de `add()` também dependia de `rowCount()` no caminho MySQL, ficando sujeito à configuração `FOUND_ROWS`.

**Correção:** MySQL faz `INSERT` simples e trata apenas a duplicata identificada por SQLSTATE `23000` e código de driver `1062`. Entradas que excedam os limites de coluna e conteúdo são verificadas antes do envio ao driver. SQLite e PostgreSQL mantêm seus caminhos `insertIgnore`.

**Regressão real em MySQL 8.4:** o primeiro `add()` retorna `true`, a tentativa idêntica retorna `false`.

### 2.5 Depreciação do PHP 8.5 bloqueava a regressão MySQL

**Reprodução:** a CI 51606975418 terminou 13/14. Todos os testes de integração executaram, mas o PHPUnit registrou uma depreciação e saiu com código 1 (`failOnDeprecation=true`). O teste novo referenciava `PDO::MYSQL_ATTR_FOUND_ROWS`, constante depreciada no PHP 8.5 em favor de `Pdo\Mysql::ATTR_FOUND_ROWS` ([migração oficial do PHP 8.5](https://www.php.net/manual/en/migration85.deprecated.php)).

**Correção:** o teste usa `Pdo\Mysql::ATTR_FOUND_ROWS` quando a classe existe (PHP 8.4+) e mantém o fallback `PDO::MYSQL_ATTR_FOUND_ROWS` para PHP 8.1–8.3. Uma verificação de tipo confirma que o índice de opção PDO é inteiro.

**Regressão:** a CI final 51608838352 passa na matriz PHP 8.1–8.5 e no serviço real MySQL 8.4, sem depreciações.

## 3. Cobertura adversarial e evidências reutilizadas

A auditoria partiu das provas específicas do P1 e aprofundou os caminhos de concorrência, resultado incerto e confiança na fila. Não repetiu mecanicamente a auditoria funcional aprovada.

| Área | Verificações e evidências |
|---|---|
| Identidade e ledger | `DeliveryId` determinístico; disputa real de seis processos com um `CLAIMED` e cinco `BUSY`; token aleatório; transições compare-and-set; proprietário antigo não sobrescreve token posterior; `accepted` nunca é reenviado; `uncertain` e `interrupted` não entram em retry automático; `reopen()` é a decisão explícita para incerteza. |
| Resultado incerto | SMTP sintético local, respostas temporárias e permanentes, perda de conexão, HTTP sintético com 4xx/5xx/timeout e processo morto durante o envio; falha confirmada é distinguida de resultado incerto. Sem e-mail ou webhook externo real. |
| Queues e Workers | Dependências públicas Queues 0.1.0 e Workers 0.1.0; mensagem por entrega; tenant e idempotency key; retry por canal; dead letter; redelivery; handler duplicado; resultado `busy`; aceitação antes e depois de redelivery; dois workers reais e concorrência multiprocesso. Não foram reimplementados filas ou workers. |
| In-app | Autorização por owner, isolamento tenant/destinatário, cursor e paginação, leitura, leitura global, arquivamento e contagem; tentativas de acesso cruzado recusadas; duplicata MySQL sob `FOUND_ROWS` agora coberta por regressão. |
| Preferências e templates | Prioridade tenant/destinatário/categoria/canal; preferências alteradas entre enqueue e entrega; opcionais respeitam preferência e transacionais não são bloqueadas; locale/fallback; HTML escapado, texto simples, placeholder ausente/inesperado, CRLF, URL hostil, Unicode, limites e profundidade. Nenhum template executa código. |
| Webhook e SSRF | Assinatura e identidade do evento; destinos por tenant; DNS hostil/rebinding, redirects, IPv4/IPv6, endereços internos e hostnames adulterados; 11 destinos hostis com DNS falso. Política anti-SSRF da dependência pública Webhook não foi relaxada. |
| Persistência | SQLite local; MySQL 8.4 e PostgreSQL 17 reais na CI; concorrência de stores, operações idempotentes, índices, DDL explícito e repetível, cursor, isolamento de tenant, lock/deadlock e resultado incerto. Nenhum DDL é executado em requisição. |
| Isolamento e dados privados | Scopes do Core e Multitenant, jobs de tenants alternados, exceções de handler/observer, limpeza, segredos em logs, payload privado em eventos, URL de webhook e credenciais SMTP. Todos os dados são sintéticos. |

As provas de processo usam servidor SMTP de captura e receptor HTTP em loopback, além de processos Workers reais. A suíte real de serviços exige os serviços definidos no workflow; não houve substituição dessas provas por mocks.

## 4. Testes, qualidade e CI

### Local (Windows, PHP 8.5.13)

- `composer check`: `composer validate --strict`, lint integral de 139 arquivos, testes Unit/Process (**146 testes, 687 assertions**), PHPStan no máximo sem baseline e `composer audit --locked` online sem advisories.
- `composer demo`: 15 verificações aprovadas.
- `composer examples/worker.php`: 2 jobs concluídos e 2 itens na caixa.
- Code Audit `scan --changed`: arquivo alterado da regressão MySQL, **0 achados**.
- A instalação de serviços MySQL/PostgreSQL/Redis não foi executada localmente; esses serviços foram validados na CI real, como previsto pelo ambiente da missão.

### CI

| Run | SHA | Resultado |
|---|---|---|
| `51580956011` (P1 funcional) | `54d51b9` | 14/14 aprovado |
| `51582449227` (P1 final) | `fc5e782` | 14/14 aprovado |
| `51606975418` | `aac3df7` | 13/14; única falha foi a depreciação do teste MySQL no PHP 8.5 descrita acima |
| **`51608838352`** | **`3fa3996`** | **14/14 aprovado** |

Na CI final:

- PHP 8.1, 8.2, 8.3, 8.4 e 8.5 em Ubuntu e Windows: 10 jobs aprovados; testes Unit/Process **146/687** em cada job.
- MySQL 8.4, PostgreSQL 17 e Redis 7.4 reais: **26 testes, 628 assertions**, aprovados. Sem testes pulados.
- Consumidor Composer limpo: Ubuntu e Windows aprovados, com autoload padrão e classmap autoritativo.
- Code Audit e metadados Git: aprovados.
- `composer audit` online: sem advisories.

## 5. Limitações e decisões operacionais

- Não há exactly-once. Um provedor pode agir e perder a resposta; o receptor deve deduplicar pelo ID de entrega quando suportado. Um resultado incerto permanece incerto e não é reenviado automaticamente.
- Não há outbox transacional. A aplicação deve enfileirar depois do commit de sua transação.
- O envelope v2 exige chave HMAC compartilhada de pelo menos 32 bytes, armazenada fora dos logs e do código. Rotação deve drenar mensagens pendentes ou usar verificação temporária de chave antiga e nova.
- Payloads v1 sem assinatura, criados pelo candidato anterior, serão recusados. A implantação do novo contrato exige que não haja mensagens v1 pendentes na fila ou que sejam tratadas explicitamente antes da troca.
- SMTP e HTTP foram testados contra receptores locais sintéticos; não se afirma entrega em provedor externo, teste físico ou tecnologia assistiva.
- Os serviços MySQL/PostgreSQL/Redis foram observados na CI, não em instâncias locais. O proprietário NTFS dos arquivos do repositório não foi verificado; nenhuma ACL ou propriedade foi alterada.
- Esta auditoria não cria tag, GitHub Release nem cadastro Packagist, e não altera produção.

## 6. Commits e encerramento

- `aac3df759547f0eabbad184ab524e4f061c07672` — autenticação completa do payload de fila e correções dos stores MySQL.
- `3fa39968266782737489a18eb72ac49bc0ff106e` — teste MySQL compatível com PHP 8.5.
- O relatório registra as evidências até a CI final `51608838352`. A publicação e o próximo marco continuam sujeitos ao procedimento da missão de release.

Nenhuma dependência publicada, produção, tag, GitHub Release ou Packagist foi alterado nesta missão.
