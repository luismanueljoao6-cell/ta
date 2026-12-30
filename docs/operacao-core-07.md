# CORE-07 — Operação e ativação controlada

Este documento complementa a PR CORE-07. Descreve os requisitos operacionais para
jobs, Outbox, notificações e fotografias privadas do Atelier. Não substitui os
testes de aceitação no ambiente de destino.

## Estado conhecido do Codespace de desenvolvimento

Na última recolha de diagnóstico:

- Ambiente Laravel: `local`, fuso horário `Africa/Luanda`.
- Base de dados: SQLite.
- Cache: `database`.
- Fila: `database`, com `retry_after=960` segundos.
- Storage privado: disco local em `storage/app/private`.
- Não havia processos persistentes de worker ou scheduler.
- Existiam 6 jobs pendentes e 0 jobs falhados.
- A migração `2026_12_01_000001_atelier_isolar_fotos_por_empresa` estava registada como executada.

Estes valores descrevem apenas o Codespace observado. Não são prova da configuração
de produção nem autorização para processar a fila.

## Bloqueios antes da ativação em produção

### 1. Base de dados e cache partilhadas

- Usar uma base de dados de produção suportada (MySQL, conforme a configuração
  validada pelo projeto).
- Todas as instâncias da aplicação e workers devem usar a mesma base de dados.
- O cache usado para locks distribuídos tem de ser partilhado por todas as
  instâncias. Os stores `database` ou `redis` podem cumprir este requisito se
  apontarem para o mesmo serviço e estiverem corretamente configurados.
- Não usar stores locais `file` ou `array` para locks que coordenam várias
  instâncias.
- Confirmar que as tabelas necessárias ao cache e às filas existem antes de
  iniciar os processos.

### 2. Workers e filas

Os jobs de lembretes, campanhas e aniversários do Atelier usam timeout de
900 segundos. A fila database está configurada com `retry_after=960`, que
deve permanecer superior ao maior timeout aplicável.

- Executar workers persistentes através de um supervisor de processos
  (por exemplo, systemd ou Supervisor).
- Definir explicitamente a ligação/fila pretendida, número de processos,
  timeout e política de reinício.
- Monitorizar jobs pendentes, falhados, duração e consumo de memória.
- Não iniciar workers enquanto existirem jobs pendentes cuja finalidade,
  tenant, canal e destinatário não tenham sido classificados.
- Não despejar payloads de jobs, destinatários ou tokens em logs partilhados.

### 3. Scheduler

O projeto regista tarefas de recuperação de notificações, Atelier, Estúdio de
Música, Subscrições e sincronização AGT. Algumas tarefas podem preparar ou
despachar mensagens e outras podem chamar serviços externos.

- Configurar apenas uma execução lógica do scheduler por ambiente, com o
  mecanismo de locks partilhados corretamente configurado.
- Usar o mecanismo Laravel recomendado de cron para executar
  `php artisan schedule:run` a cada minuto, ou um processo scheduler persistente
  equivalente.
- Antes da primeira execução, rever campanhas agendadas antigas, notificações
  na Outbox, jobs pendentes e configuração de canais.
- Não executar manualmente `schedule:run`, `schedule:work` ou comandos de
  recuperação como teste inicial num ambiente com dados reais.
- Ativar tarefas de forma controlada, observando os resultados antes de
  permitir o processamento normal.

### 4. Fotografias privadas do Atelier

O modelo `PedidoFoto` fixa atualmente o disco privado em `local`, e a migração
de isolamento copia para esse disco. A configuração genérica
`FILESYSTEM_DISK` ou a existência de um disco S3 não altera este contrato.

- Em implantação com uma única instância, garantir que o volume local é
  persistente, incluído nos backups e restaurável.
- Em implantação com várias instâncias, todas devem aceder ao mesmo volume
  privado persistente, ou deve ser implementada e testada uma alteração explícita
  do contrato de disco antes da implantação.
- Não assumir que configurar S3 transfere as fotografias: a implementação
  atual usa explicitamente `PedidoFoto::DISCO = 'local'`.
- Garantir que o disco legado `public` permanece disponível durante a janela
  de migração e recuperação, até à confirmação do inventário do ambiente-alvo.
- Nunca expor a pasta privada através do servidor web.

### 5. Migração de fotografias

A migração é aditiva: copia, valida SHA-256 e só depois atualiza o caminho na
base de dados; preserva os ficheiros de origem. O método `down()` não move os
ficheiros de volta para caminhos partilhados.

Antes de a executar no ambiente-alvo:

1. Colocar a aplicação em janela de manutenção ou impedir alterações concorrentes
   aos pedidos/fotografias.
2. Criar backup consistente da base de dados e dos discos privado e legado.
3. Verificar a integridade do backup e registar inventário de IDs, empresa,
   caminhos, disco de origem, existência e checksum.
4. Confirmar que cada caminho pertence aos namespaces esperados e que não há
   caminhos partilhados por empresas diferentes.
5. Executar a migração uma vez, através do processo normal de deployment.
6. Repetir o inventário e confirmar existência e checksum de cada destino.
7. A migration de limpeza não remove ficheiros. Executar primeiro
   `php artisan atelier:fotos-legadas-limpar` (simulação) e rever o inventário.
8. Só depois de aprovação operacional, backup restaurável e janela de manutenção,
   executar `php artisan atelier:fotos-legadas-limpar --confirmar`. O comando
   valida os checksums e coloca ficheiros sem referência em quarentena privada
   antes de retirar os originais da área pública.

Não usar `migrate:fresh` nem apagar ficheiros de origem durante `php artisan migrate`.
A opção `--confirmar` autoriza uma operação destrutiva e não deve ser incluída
em scripts automáticos de deployment. Um ensaio no Codespace não substitui o
inventário e backup do ambiente-alvo.

## Testes de notificações sem destinatários reais

O canal `atelier.mail` usa o transporte de e-mail configurado no Laravel e
envia de forma síncrona quando o worker processa a Outbox. O transporte
`log` regista a mensagem localmente; o transporte `array` mantém mensagens
em memória para testes. Nenhum deles valida a entrega num fornecedor externo.

Para validar um fornecedor:

1. Usar uma conta sandbox/teste do fornecedor, se disponível.
2. Usar exclusivamente endereços controlados pela equipa e previamente
   autorizados para o ensaio.
3. Não colocar credenciais no repositório, em comandos partilhados ou em logs.
4. Confirmar o estado da Outbox e os registos do fornecedor sem expor o
   endereço completo nem o conteúdo da mensagem.
5. Não repetir automaticamente mensagens cujo resultado seja indeterminado;
   reconciliar o estado antes de qualquer reenvio.

WhatsApp e SMS permanecem desativados até à validação técnica do fornecedor e
à confirmação dos requisitos legais aplicáveis à transferência internacional
de dados. Não desativar a exigência de autorização APD como atalho de teste.

## Tratamento dos jobs já pendentes no Codespace

A contagem de 6 jobs pendentes não identifica o seu conteúdo nem prova que sejam
seguros de processar. Antes de qualquer worker:

- identificar a classe/tipo de cada job e a fila a que pertence, sem publicar
  payloads, contactos, tokens ou dados pessoais;
- determinar se pode enviar e-mail, WhatsApp, SMS, sincronizar dados fiscais ou
  alterar estado de negócio;
- confirmar o tenant e a idempotência;
- decidir explicitamente se cada job deve ser mantido, cancelado ou processado
  num ambiente isolado com serviços falsos.

Até essa revisão, não iniciar workers nem executar comandos que consumam a fila.

## Critérios de aceitação operacional

- [ ] Ambiente-alvo e versão do código identificados.
- [ ] Backup da base de dados e dos discos criado e restaurável.
- [ ] Inventário pré e pós-migração sem ficheiros órfãos ou checksums divergentes.
- [ ] Base de dados e cache partilhadas confirmadas em todas as instâncias.
- [ ] Volume privado persistente e acessível a todas as instâncias confirmado.
- [ ] Workers supervisionados, com timeout e `retry_after` compatíveis.
- [ ] Scheduler único, com locks partilhados, ativado de forma controlada.
- [ ] Jobs e Outbox pendentes classificados antes do processamento.
- [ ] Teste de e-mail concluído com sandbox e destinatário controlado.
- [ ] WhatsApp/SMS mantidos bloqueados até validação técnica e legal.
- [ ] Monitorização, alertas e procedimento de recuperação documentados.

## Manutenção agendada e proteção contra comandos destrutivos

O Core agenda, diariamente e na hora local de Luanda:

- \`sanctum:prune-expired --hours=48\` às 03:30: remove tokens Sanctum expirados há pelo menos 48 horas.
- \`auth:clear-resets\` às 03:35: remove tokens expirados de redefinição de palavra-passe.
- \`queue:prune-failed --hours=720\` às 03:40: remove jobs falhados com mais de 30 dias.
  O período é configurável por \`CORE_JOBS_FALHADOS_RETENCAO_HORAS\`; valor 0 desativa esta limpeza.
  O driver de jobs falhados deve ser \`database-uuids\`.

As tarefas usam \`withoutOverlapping\` e \`onOneServer\`. Em instalações com várias
instâncias, é obrigatório usar cache/locks partilhados. O cron Laravel deve executar
\`php artisan schedule:run\` a cada minuto. A limpeza do histórico de auditoria
(\`activitylog:clean\`) não é agendada: a retenção depende de decisão legal/fiscal.

Em produção, ficam bloqueados \`migrate:fresh\`, \`migrate:refresh\`,
\`migrate:reset\`, \`migrate:rollback\` e \`db:wipe\`, mesmo com \`--force\`.
O Laravel protege os comandos fresh/refresh/reset/wipe através de
\`DB::prohibitDestructiveCommands()\`; \`migrate:rollback\` recebe também uma proibição
explícita. A configuração \`CORE_PROIBIR_COMANDOS_DESTRUTIVOS\` permite desligar o bloqueio
apenas numa emergência aprovada; depois de executar a operação, deve ser reposta e
a cache de configuração reconstruída.

A política global \`Password::defaults()\` exige por omissão 12 caracteres nas palavras-passe
novas (configurável por \`CORE_PASSWORD_MIN\`, nunca abaixo de 8), sem regras artificiais
de composição. Em produção, usa \`uncompromised()\` do Laravel, com k-anonymity para
verificar fugas conhecidas. Uma indisponibilidade do serviço não bloqueia a validação;
o timeout padrão do Laravel é 30 segundos e a exceção é reportada.

## Gate de configuração de pré-produção

Executar `php artisan core:producao-verificar` no ambiente de destino, depois de
reconstruir a configuração em cache. O comando é apenas de leitura: não executa
migrações, não altera configurações nem inicia workers. Termina com código 1
quando encontra erros; `--estrito` também transforma avisos em falhas.

Verifica configuração de aplicação e chave de cifra, HTTPS, driver e ligação
à base de dados, migrações pendentes, fila persistente (incluindo todos os
destinos de `failover`), armazenamento de jobs falhados, cache, e-mail,
sessões, níveis de log de todos os canais do stack e principais opções do Core.

Este gate não comprova backups/restauros, processos workers e scheduler ativos,
entrega real de e-mail, DNS/TLS externo, monitorização/alertas, disponibilidade
de fornecedores nem conformidade AGT/APD. Esses pontos continuam sujeitos à
checklist operacional e a testes no ambiente-alvo. O comando não autoriza por si
só a entrada em produção.

## Limite de conclusão

Os testes automatizados e os workflows CI aprovados validam o código nos
ambientes de teste definidos. Não certificam a infraestrutura de produção,
não executam um ensaio de migração no ambiente real, não validam fornecedores
externos e não constituem certificação fiscal ou regulatória.

## Nota de actualização documental (2026-12-30)

As contagens de jobs pendentes/falhados e os detalhes do Codespace descritos no início deste documento são uma fotografia de diagnóstico anterior, não um valor actual garantido. Antes de activar workers, scheduler ou notificações num ambiente, repetir a consulta nesse ambiente e classificar os registos reais. A PR #281 não executa jobs nem provisiona staging. Os critérios de backups, storage privado, Outbox, destinatários de teste e supervisão continuam a ser critérios de aceitação, não resultados automaticamente satisfeitos pela CI.
