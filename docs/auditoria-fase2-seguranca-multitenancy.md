# Auditoria — Fase 2: Segurança e multi-tenancy

Método: leitura do código dos módulos Core, Subscrições, Faturação (serviços de numeração e SAF-T), Armazém, Estúdio e partes do Atelier, sem ferramenta de pesquisa global. Não foi executada em MySQL. O que não foi lido está listado em «Ainda por auditar».

## Já correto (verificado no código)

- `TenantScope` é fail-closed; `TenantManager` é `scoped` e `semTenant()` restaura o estado em `finally`.
- `IdentificarTenant` limpa o estado, verifica `ativo` a cada pedido e trata super admins sem tenant; corre antes do route model binding.
- Jobs: `ProcessNotificationJob` leva o `empresaId`; o tenant e o team do Spatie são limpos entre jobs.
- `UtilizadorController`, `EmpresaController` e os FormRequests verificam empresa e papel; `is_super_admin` não é atribuível em massa.
- Webhook ProxyPay: HMAC-SHA256 do corpo original, `hash_equals`, falha fechado sem API key, evento guardado antes de responder 2xx, idempotente por hash do corpo.
- `NumeracaoService` e `SafTExportService` filtram sempre por `empresa_id` explícito.
- Armazém: inventários e stock filtram por `empresa_id` explícito, usam `lockForUpdate`, validam que a linha pertence ao inventário e à empresa; rotas com `permission:` e `throttle`.
- Portal do Estúdio: token guardado em SHA-256 com expiração, lido só da rota, cabeçalhos `no-store`/`no-referrer`/`noindex`, tenant limpo em `finally`.
- Models com `empresa_id` sem `BelongsToTenant` por decisão deliberada, agora registados e cobertos por teste: `User`, `EmpresaServico`, `Perfil` e `PortfolioItem` (Atelier; lidos sem tenant pela landing pública — a área admin filtra por `empresa_id` do utilizador, exige Administrador e limita o upload a jpg/png/webp até 4 MB) e `AgtSubmissao` (acedida pela relação `agtSubmissao()` dos documentos, que já têm TenantScope, e por comandos/jobs entre empresas).

## Corrigido neste PR

| # | Prio | Problema | Correção |
|---|------|----------|----------|
| 1 | P2 | `config/queue.php`: `after_commit` a `false` (jobs podiam correr antes do commit) | `QUEUE_AFTER_COMMIT`, por omissão `true` |
| 2 | P2 | `config/session.php`: cookie `secure` e sessão cifrada desligados por omissão | ligados por omissão em `APP_ENV=production` (override por env) |
| 3 | P2 | `LoginRequest`: conta desativada com palavra-passe certa não contava para o limitador | `RateLimiter::hit` nesse caminho + teste |
| 4 | — | Nada impedia um model novo com `empresa_id` de esquecer `BelongsToTenant` | teste `ModelosDeNegocioUsamTenantTest` (exceções justificadas) |
| 5 | P1 | `BelongsToTenant`: criar/atualizar/eliminar sem tenant nem bypass eram sempre permitidos | `core.tenant.escritas_sem_contexto` = `permitir` (testes) / `avisar` (omissão) / `bloquear` (fail-closed); testes em `EscritasSemContextoTest`, incluindo o registo público em modo `bloquear` |

## Rollout do modo de escritas sem contexto

1. Deploy com o padrão (`avisar`): nada muda para os utilizadores; os logs passam a ter «Escrita sem tenant identificado nem bypass explícito».
2. Durante uns dias, rever esses avisos (model, operação, consola/HTTP). Cada um é um fluxo legítimo a envolver em `TenantManager::semTenant()` ou a correr com tenant, ou um bug. Atenção especial: landing pública do Estúdio, webhook ProxyPay, Atelier público e jobs.
3. Sem avisos legítimos: `CORE_TENANT_ESCRITAS_SEM_CONTEXTO=bloquear` em produção.
4. Para ver o que os testes cobrem: `CORE_TENANT_ESCRITAS_SEM_CONTEXTO=bloquear php -d memory_limit=1G artisan test` (esperam-se falhas em factories que escrevem sem tenant — são informativas, não bugs de produção).

## Pendente (não alterado)

- **P2 — E-mail não verificado**: `User` implementa `MustVerifyEmail`, mas o registo autentica logo e não encontrei o middleware `verified` nas rotas lidas. Confirmar se é intencional.
- **P2 — Login**: a mensagem para conta desativada ainda distingue o motivo (só depois de acertar a palavra-passe). Decisão de produto: manter a mensagem útil ou torná-la genérica.
- **P2 — `NumeracaoService::hashDoDocumentoAnterior`**: consulta só por `serie_id` em `semTenant()`. Seguro hoje (a série vem filtrada por empresa); passar `empresaId` como defesa em profundidade.
- **P3 — `core.super_admin_emails`**: resolvido nesta consolidação. A pesquisa no repositório confirmou que a chave não tinha consumidor; foi removida da configuração do Core. A promoção de superadministradores continua a exigir atribuição explícita, fora do registo público.
- **P3 — Armazém sem `servico:`**: as rotas só têm `auth`, `tenant`, `subscricao.ativa` e `permission:`; o Armazém acompanha a Faturação (que nunca se remove). Seguro hoje; acrescentar `servico:faturacao` por coerência exige adaptar os testes do Armazém.
- **P3 — Portal do Estúdio (confirmado em 30/12/2026):** `VerificarTokenPortalCliente` valida o hash/expiração do token e define o tenant, mas não verifica `Empresa::temServico(Servico::Estudio)` nem `Empresa::temAcesso()`. As rotas `/portal/{token}` só aplicam `throttle:estudiomusica-portal` e `portal.cliente`; ao contrário da landing `/estudio/{empresa}`, não passam por `servico.empresa:estudio`. Assim, um link ainda válido continua a permitir consultar/aprovar/descarregar (sujeito às regras financeiras) após desactivação do serviço ou expiração da subscrição. **Decisão pendente:** confirmar se o portal do cliente deve continuar disponível para consulta/entrega após cancelamento; se não, aplicar a regra no middleware e cobrir com testes de token válido + serviço/subscrição inactivos. Não bloquear por inferência sem decisão de produto.
- **P3 — Landing do Estúdio** usa o `id` numérico da empresa no URL (enumerável); o Atelier usa slug.
- **P3 — Docblock de `AgtSubmissao`** diz que nunca é exposta em pedidos HTTP, mas o estado AGT parece ser mostrado na interface através de `agtSubmissao()`; o isolamento vem do documento. Não carregar essa relação em `semTenant()` sem filtrar por empresa, e corrigir o comentário.
- **P3 — `AtualizarEmpresaRequest`**: o bloqueio do NIF só considera faturas `emitida` (não recibos, notas, anuladas).
- **P3 — `TenantManager::clear()`** não repõe a flag de bypass (mitigado pelo `finally`).
- **P3 — Comentários desatualizados** em `Subscricoes/routes/web.php` e `SubscricaoController` dizem que o binding corre antes do tenant; `bootstrap/app.php` já corrige a ordem.
- **P3 — `ProcessarPagamentoConfirmadoJob`** leva o payload do gateway sem `ShouldBeEncrypted`.

## Ainda por auditar

Controllers e jobs do Atelier (além de perfil e portfólio), restantes usos de `withoutGlobalScopes()` na Faturação, seeds de permissões Spatie e concorrência nas operações financeiras fora do Armazém e da numeração.

## Produção

Servir só por HTTPS e configurar `TRUSTED_PROXIES` com os IPs do proxy. `SESSION_SECURE_COOKIE` e `SESSION_ENCRYPT` passam a `true` por omissão em `APP_ENV=production`; em staging sem HTTPS definir `SESSION_SECURE_COOKIE=false` explicitamente.


## Auditoria complementar — limites comerciais dos planos (30/12/2026)

Âmbito: leitura dos contratos, resolver de limites, configuração/seeder de planos, emissão de facturas e gestão de utilizadores. Esta análise é estática; não executou testes nem consultou a base de dados de produção.

### Confirmado no código

- O Core expõe `LimitesDaEmpresa::limite(Empresa, chave)`. `SemLimites` devolve `null` (sem limite); o provider de Subscrições substitui essa implementação por `LimitesPlanoService`.
- `LimitesPlanoService` procura a subscrição activa da empresa por `empresa_id), com `termina_em` nulo ou futuro; usa os limites guardados na subscrição, depois os limites do plano, e, sem subscrição válida, `subscricoes.limites_sem_plano`.
- Os limites sem plano são configuráveis por ambiente: `max_utilizadores` (predefinição 3) e `max_faturas_mes` (predefinição 50).
- Os pacotes definidos em `PlanosSeeder` têm `max_utilizadores` de 2, 5, 5 e ilimitado, respectivamente. Todos definem `max_faturas_mes = null` (sem limite).
- A emissão de facturas chama `GuardaEmissao::garantirLimiteMensalFaturas()` dentro da transacção; bloqueia a linha da empresa, conta facturas emitidas no mês e recusa a emissão quando o limite foi atingido. A reemissão de factura já emitida não consome outra vaga.
- A gestão de utilizadores aplica `max_utilizadores` ao criar convites, aceitar convites e reactivar contas. As operações críticas usam transacção e bloqueio da empresa; os convites pendentes contam para a capacidade ao convidar, e a aceitação volta a validar os utilizadores activos.
- Existem testes de feature para o limite mensal de facturas (`LimiteMensalFaturasTest`), para convites/gestão de utilizadores e para a selecção dos limites do plano/subscrição. A existência dos testes não equivale a uma execução nesta auditoria.
- A API do Core define um rate limit de 60 pedidos por minuto por utilizador autenticado (ou IP como fallback). É uma protecção técnica geral, não um limite comercial configurado por plano.

### Lacunas e riscos por validar

- Nas pesquisas ao código e configuração não foram encontrados consumidores para limites de armazenamento, número de operações, tarefas em background ou concorrência por plano. O contrato aceita chaves arbitrárias, mas isso não significa que esses limites estejam implementados.
- Não foi encontrada aplicação de limites comerciais de plano no Armazém, Atelier ou Estúdio, para além do limite de facturas aplicado pelo serviço fiscal central e do limite de utilizadores aplicado pelo Core.
- O painel apresenta a utilização de utilizadores a partir do snapshot da subscrição; não é, por si só, uma barreira de autorização. A protecção efectiva está nos serviços de convite/aceitação/reactivação.
- `PlanosSeeder` usa `firstOrCreate`: voltar a executar o seeder não actualiza os limites dos planos que já existam. Os valores do seeder não provam os valores actualmente guardados na base de dados de produção; é necessário comparar os registos reais antes de declarar os planos comerciais conformes.
- A aplicação de `lockForUpdate()` foi confirmada por leitura do código, mas esta auditoria não executou concorrência real em MySQL para convites, reactivação ou limites mensais de facturas.
- Não foi demonstrado que todos os caminhos de criação de utilizadores, API, importações, comandos e jobs passem pelos mesmos serviços de aplicação. A cobertura deve ser fechada com pesquisa de todos os pontos de escrita e testes de bypass.

### Próximas verificações necessárias

1. Inventariar todos os pontos de criação/reactivação de utilizadores e emissão de facturas, incluindo API, jobs, comandos e importações.
2. Executar testes de concorrência real em MySQL para a última vaga de utilizadores e a última factura do mês.
3. Comparar os limites do seeder, configuração e planos efectivamente persistidos em staging/produção.
4. Decidir comercialmente se armazenamento, operações, tarefas em fila e concorrência devem ter quotas por plano; só depois definir chaves e pontos de enforcement.
5. Não tratar o rate limit geral de 60/min como substituto de quotas comerciais por plano.


### Auditoria complementar — armazenamento e limites de upload (30/12/2026)

A leitura das validações de upload confirma limites por ficheiro/pedido, mas não uma quota acumulada por empresa:

- Atelier: fotografias de pedidos até 4 MB cada, máximo de 10 por pedido; fotografias de portfólio até 4 MB cada.
- Estúdio: versões de áudio até 50 MB por ficheiro, com validação do MIME detectado pelo conteúdo e gravação no disco privado `local`, sob uma pasta identificada pela empresa.
- Faturação: evidências anexadas a notas até 10 MB por ficheiro, em PDF/JPG/PNG, guardadas no disco privado `local`.
- O README do Estúdio alerta que `upload_max_filesize` e `post_max_size` do PHP têm de ser ajustados para permitir os uploads de 50 MB; a validação Laravel não substitui esses limites de infraestrutura.

**Lacuna confirmada:** não foi encontrado limite de armazenamento total por empresa, contagem máxima acumulada de ficheiros, quota de áudio/fotografias/anexos por plano, nem mecanismo de bloqueio quando o consumo total atinge uma quota. Os limites de 4/10/50 MB são limites de upload, não quotas comerciais.

**Impacto:** uma empresa pode continuar a acumular ficheiros enquanto houver capacidade física no disco. Em alojamento partilhado ou multi-instância, o consumo não está associado ao plano e não há uma barreira aplicacional para evitar que um tenant ocupe o armazenamento disponível.

**Não alterar nesta fase:** definir quotas exige decisão comercial (unidades, limites por plano, tratamento de ficheiros derivados/previews e retenção), instrumentação de consumo por empresa, reconciliação com ficheiros existentes e enforcement transaccional/concorrente. Não apagar nem mover ficheiros para simular uma quota.



### Auditoria de bypass — criação de utilizadores e emissão de facturas (30/12/2026)

Foram pesquisados os pontos de escrita no código da branch `main` (commit de referência `6e65326a3cc4e71678517552e2bd03aee034c88e`) e os serviços/rotas relevantes foram lidos integralmente ou nas secções de escrita.

#### Utilizadores

- A pesquisa encontrou duas criações de utilizadores de negócio fora dos testes: `RegistoEmpresaService::registar()` e `ConviteService::aceitar()`.
- O registo público cria uma empresa nova, um primeiro Administrador e inicia o período experimental numa única transacção. Este primeiro utilizador é o bootstrap da empresa; não existe ainda um plano/subscrição activo a aplicar-lhe o limite de utilizadores. A rota pública tem `throttle:5,10` por IP. A quota do trial aplica-se às vagas adicionais.
- A criação subsequente é feita por `ConviteService`: valida permissão e papel, bloqueia a linha da empresa, conta utilizadores activos e convites pendentes, e volta a verificar o limite ao aceitar o convite. O convite pendente é contado na emissão para reservar a vaga.
- A reactivação de conta passa por `UtilizadorController::alternarAtivo()`; a alteração e a contagem do limite são serializadas por bloqueio da empresa dentro da transacção.
- A API versionada do Core expõe dados da empresa e gestão de tokens; a API versionada da Faturação encontrada é apenas `GET /api/v1/faturacao/faturas`. Não foi encontrado endpoint API de criação de utilizadores nem de emissão fiscal.
- Pesquisas por `User::forceCreate`, `User::firstOrCreate`, `User::updateOrCreate`, `DB::table('users')->insert` e relações `utilizadores()->create` não revelaram outro caminho de escrita de utilizadores de negócio. Esta é uma pesquisa estática por padrões, não uma prova formal de inexistência de qualquer escrita indirecta.

#### Facturas

- A criação de rascunhos é centralizada em `FaturaService::criarRascunhoTipo()`; valida tenant/cliente/linhas e grava o rascunho, mas não consome quota mensal nessa fase.
- A emissão é centralizada em `FaturaService::emitir()`: relê a factura com `lockForUpdate()`, devolve imediatamente se já estiver emitida, chama `GuardaEmissao::garantir()` e `garantirLimiteMensalFaturas()` antes de atribuir número e assinar.
- A emissão de FA também passa pelo mesmo serviço e, portanto, pelo mesmo limite mensal de facturas emitidas.
- A rota API de Faturação encontrada é somente de leitura. Não foi encontrado caminho alternativo de emissão por controller/API; os módulos consumidores usam os serviços/gateway centrais.
- O limite mensal aplica-se a documentos emitidos, não a rascunhos. É necessário confirmar que esta distinção corresponde à regra comercial pretendida.

#### Cobertura de testes e concorrência

- Existe `LimiteMensalFaturasTest` para as regras de limite mensal.
- A emissão concorrente de facturas tem testes reais em MySQL já registados na auditoria anterior.
- A pesquisa não encontrou teste de concorrência real em MySQL para duas operações simultâneas de convite/aceitação ou reactivação na última vaga de utilizadores.
- O bloqueio da empresa sugere serialização correcta, mas não substitui o teste com processos independentes e motor MySQL real. Não foi executado qualquer teste nesta revisão.

#### Estado

Não foi identificado, nos padrões e caminhos inspeccionados, um bypass directo de criação de utilizadores ou de emissão fiscal. A criação inicial do primeiro Administrador é uma excepção de bootstrap deliberada; a API de negócio identificada é de leitura. Permanecem por fechar os testes concorrentes de utilizadores, a confirmação comercial de que rascunhos não contam para quota e a revisão exaustiva de todos os pontos de escrita indirectos.


### Auditoria de gestão flexível de módulos e renovação da subscrição (30/12/2026)

**Decisão de produto confirmada pelo proprietário:** a empresa deve poder combinar os módulos de que necessita, e o Administrador da empresa pode escolher/adicionar módulos livremente. O produto não deve tratar a lista inicial de serviços de um plano como um catálogo fechado que impeça essa escolha.

Esta decisão altera a interpretação da constatação anterior: a capacidade de `ServicoController::atualizar()` activar qualquer combinação válida não é, por si só, um bypass de entitlement nem deve ser bloqueada apenas por os serviços não constarem da lista inicial do plano.

#### Comportamento confirmado no código

- `ServicoController::atualizar()` aceita uma lista de serviços válidos, autoriza o Administrador pela Policy e chama `Empresa::definirServicos()` numa transacção. A Faturação é incluída automaticamente como dependência dos outros módulos.
- `SubscricaoService::iniciar()` cria a subscrição com snapshots de `servicos` e `limites` copiados do plano escolhido.
- `PagamentoService::confirmar()` volta a aplicar à empresa a lista `Subscricao::servicos` (ou, para subscrições antigas, `Plano::servicos`) através de `Empresa::definirServicos()`. Este método define exactamente os serviços activos e desactiva os que não constam da lista.
- Consequentemente, se o Administrador adicionar um módulo em `/servicos` depois da contratação e essa escolha não for reflectida no snapshot da subscrição, a próxima confirmação de pagamento/renovação pode desactivar esse módulo. O código actual não sincroniza a escolha feita no Core de volta para `Subscricao::servicos`.
- Na leitura dos fluxos inspeccionados não foi encontrada uma tabela de preços por módulo, uma cobrança incremental automática por serviço, nem uma rotina que actualize o valor da subscrição quando o Administrador altera a combinação. Isto não prova que não exista uma regra comercial fora do código; essa regra ainda precisa de ser definida.

#### Classificação revista

- **Não classificar como vulnerabilidade P1 o simples facto de o Administrador adicionar módulos livremente**: esse comportamento corresponde à decisão de produto.
- **P1 — risco de perda de configuração/serviço na renovação:** a renovação pode substituir a selecção actual do Administrador pela lista antiga guardada na subscrição/plano. É uma divergência funcional confirmada pela leitura estática do fluxo.
- **Regra de cobrança por definir:** a escolha livre pode ser incluída no preço contratado, cobrada por módulo, ou sujeita a uma combinação personalizada. A expressão “adicionar livremente” define quem escolhe, mas não determina por si só o preço nem o momento em que uma alteração produz efeitos.

#### Correcção de desenho recomendada — ainda não implementada

1. Definir uma única fonte de verdade para a combinação contratada/activa, sem manter snapshots contraditórios entre `empresa_servicos` e `subscricoes.servicos`.
2. Quando o Administrador altera a combinação, persistir a nova selecção contratual de forma transaccional e auditável, em vez de actualizar apenas `empresa_servicos`.
3. Na renovação, preservar a combinação contratada mais recente; não repor cegamente a lista original do plano.
4. Se houver preço por módulo, calcular e guardar o valor/itens contratados no momento adequado, com histórico e reconciliação do pagamento. Não activar módulos pagos antes da confirmação exigida pela regra comercial.
5. Definir o efeito temporal de uma alteração: imediato, no próximo ciclo, ou após pagamento/reconciliação.
6. Cobrir com testes: adicionar/remover módulos, dependências da Faturação, renovação sem alteração, renovação após alteração, pagamento duplicado, mudança de plano e subscrições antigas sem snapshot.

**Estado:** decisão de produto registada; divergência técnica de renovação identificada; código não alterado nesta etapa. Não foram executados testes nesta revisão. A implementação fica pendente da definição comercial do preço e do momento de activação das alterações.

#### Verificação complementar — renovação, snapshot e preço (30/12/2026)

A leitura adicional de `SubscricaoService::gerarRenovacao()`, `criarPagamento()` e `PagamentoService::confirmar()` confirma o mecanismo exacto da divergência:

- A renovação automática reutiliza a mesma linha de `Subscricao`; não cria uma nova subscrição nem actualiza o campo `servicos` com a selecção actual de `empresa_servicos`.
- `criarPagamento()` calcula o valor a partir de `Subscricao::preco` por omissão (`subscricoes.renovacao_preco=contratado`); só usa o preço actual do plano se a configuração for `atual`. Não calcula preço com base nos módulos actualmente activos.
- Ao confirmar qualquer pagamento dessa subscrição, `PagamentoService::confirmar()` volta a aplicar `Subscricao::servicos` (ou `Plano::servicos` quando o snapshot é nulo) à empresa. Assim, o problema também pode ocorrer numa renovação paga, não apenas numa nova compra ou mudança de plano.
- O cancelamento/retoma da renovação automática altera apenas `renovacao_automatica` e `cancelada_em`; não sincroniza a lista de serviços.
- A página pública dos planos contém a mensagem «Ao confirmar o pagamento, os serviços da empresa passam a ser os deste pacote», que descreve o comportamento de substituição do pacote na compra inicial, mas não explica a gestão flexível posterior.

**Conclusão técnica:** a renovação preserva o preço contratado, mas não preserva necessariamente a combinação de módulos que o Administrador escolheu depois da contratação. A lista activa da empresa e o snapshot da subscrição podem divergir; a confirmação seguinte volta a aplicar o snapshot antigo. Esta conclusão resulta da leitura estática do fluxo; não foi executado teste de regressão nesta auditoria.

**Desenho de correcção a fechar antes de alterar código:**
1. Separar explicitamente o pacote-base do plano da combinação de módulos actualmente contratada pela empresa.
2. Guardar alterações de módulos como operações auditáveis, com autor, data, módulos adicionados/removidos, preço anterior/novo e data de eficácia.
3. Definir se a renovação usa a combinação guardada no início do ciclo ou a combinação efectiva no próximo ciclo; não inferir a regra a partir do snapshot antigo.
4. Calcular o preço a partir dos módulos contratados quando a política comercial assim o determinar e congelar o valor/itens na intenção de pagamento, para que uma alteração posterior não mude uma cobrança já criada.
5. Fazer a confirmação do pagamento aplicar exactamente a combinação e o preço associados àquela cobrança, sem reverter alterações posteriores indevidamente.
6. Acrescentar testes para: alteração de módulos após contratação; renovação sem alterações; alteração imediatamente antes/depois da criação da referência; alteração durante pagamento pendente; confirmação duplicada; preço configurado como `contratado` e `atual`; e migração de subscrições antigas.

**Estado:** comportamento de reposição do snapshot confirmado por leitura de código; não corrigido. O valor dos módulos adicionais e a data de eficácia ainda carecem de decisão comercial. Nenhum teste foi executado nesta revisão.

#### Rastreio dos pontos de escrita e intenção do snapshot

- A pesquisa de referências a `definirServicos()` encontrou a gestão interactiva em `ServicoController::atualizar()`; o método delega a persistência em `Empresa::definirServicos()`.
- `RegistoEmpresaService::registar()` usa `Empresa::aderirServicos()` para a configuração inicial da empresa. Nas pesquisas efectuadas não foi identificado outro fluxo de negócio que sincronize a selecção de módulos para `Subscricao::servicos`. Trata-se de pesquisa estática por referências e padrões, não de prova formal de inexistência de escrita indirecta.
- A migration `2026_10_12_000001_add_snapshot_to_subscricoes_table.php` documenta expressamente que o snapshot de período, limites e serviços existe para impedir que alterações futuras ao plano modifiquem retroactivamente uma subscrição já comprada; também preenche os snapshots existentes a partir do plano associado.
- Por isso, não se deve corrigir a divergência simplesmente substituindo o snapshot histórico pelo estado actual da empresa. A solução deve preservar os termos originais da compra e registar alterações posteriores como adendas/versões contratuais, com efeito temporal e preço definidos. A confirmação de um pagamento deve referir-se à versão contratual associada àquela cobrança.

**Implicação arquitectural:** manter a fotografia histórica da compra e criar um registo versionado de alterações de módulos é mais seguro do que reutilizar `Subscricao::servicos` como se fosse simultaneamente histórico imutável e configuração dinâmica. Esta é uma recomendação de desenho, ainda não implementada.

#### Auditoria complementar — reconciliação, expiração e confirmação manual (30/12/2026)

**Salvaguardas confirmadas por leitura estática:**
- `PagamentoService::confirmar()` relê o pagamento com `lockForUpdate()`, valida o estado, validade da referência e valor recebido; a transacção bloqueia também a subscrição e a empresa antes de estender o período.
- Webhook automático não confirma estados `expirado`/`falhado`; esses casos exigem reconciliação manual.
- A confirmação manual por comando exige superadministrador global activo, valor exacto, referência de comprovativo e justificação com pelo menos 15 caracteres. Regista sucesso e recusa no activity log, e tenta resolver os eventos de webhook da mesma referência.
- Cancelar renovação bloqueia a subscrição, desliga a renovação e invalida pagamentos pendentes; falhas de cancelamento no fornecedor ficam sinalizadas para repetição pela reconciliação.
- A geração de renovação verifica sob lock estado activo, validade e renovação automática, reutiliza referências pendentes válidas e revalida depois da chamada externa ao gateway.
- A rotina diária expira referências vencidas, cancela subscrições pendentes sem pagamento vivo, termina trials, suspende subscrições vencidas e expira períodos de tolerância. Recarrega subscrições/empresas sob lock antes de suspender ou expirar; não cancela uma subscrição pendente se encontrar pagamento confirmado.

**Lacuna de autorização na fronteira do serviço — P2 (endurecimento):**
- `PagamentoService::confirmar()` é um método público e aceita qualquer instância `User` não nula como `$confirmadoPor`. A presença desse parâmetro activa a excepção de reconciliação manual para pagamentos `expirado`/`falhado`; o método não verifica, por si próprio, se o utilizador é superadministrador global activo.
- A verificação existe em `ConfirmarPagamentoManualCommand::handle()`, que actualmente é o único ponto de produção encontrado a chamar o serviço com um operador. A pesquisa de referências encontrou também o Job de webhook (que passa `null`) e testes. Não foi identificado endpoint HTTP de confirmação manual.
- Portanto, não há evidência de um bypass HTTP actualmente explorável. Contudo, a autorização depende do chamador e pode ser contornada por um futuro controller/job/integração que passe um utilizador comum. A regra de superadministrador deve ser imposta no próprio serviço ou através de um comando/serviço de domínio dedicado, sem confiar apenas no controller/CLI. A confirmação de webhook deve continuar a usar a via automática e não receber identidade de utilizador.
- Testes necessários: utilizador comum inactivo/activo não consegue reconciliar; superadministrador inactivo não consegue; superadministrador activo consegue apenas com valor/comprovativo/justificação válidos; webhook não pode usar a via manual.

**Cobertura identificada (existência, não execução nesta revisão):**
- `FluxoPagamentoTest`, `SegurancaPagamentoTest`, `ConfirmacaoManualTest` e testes do Job cobrem idempotência, valor exacto, webhook atrasado, cancelamento de renovação, confirmação manual e preservação de subscrição com pagamento confirmado.
- Não foi comprovada nesta etapa uma suite concorrente real MySQL para corrida entre expiração diária, confirmação manual e webhook, nem uma prova de ponta a ponta com o gateway real.
- O scheduler está configurado para executar a rotina diária às 02:00 com `withoutOverlapping()`; isto não substitui a protecção por locks na BD nem prova que o scheduler/worker estejam operacionais no ambiente de destino.

**Estado:** salvaguardas existentes e lacuna P2 documentadas. Nenhum código foi alterado e nenhum teste foi executado nesta revisão.


#### Auditoria complementar — corrida na preparação de referências de pagamento (30/12/2026)

**P2 — uma preparação ainda em curso pode ser descartada como abandonada e originar referências concorrentes.**

Leitura estática de `SubscricaoService::iniciar()`, `descartarPreparacaoAbandonada()`, `pedirReferenciaAoGateway()` e `ReconciliarPagamentosCommand::descartarPagamentosSemReferencia()`:

- A criação local do pagamento/subscrição ocorre numa transacção com lock da empresa, mas a chamada externa `gerarReferencia()` é feita depois do commit, sem manter um lock/lease que identifique a operação como ainda em curso.
- A configuração `subscricoes.preparacao_abandonada_minutos` (mínimo 1; valor por omissão indicado no código como 2 minutos) permite que um segundo pedido de subscrição descarte um pagamento pendente sem referência e cancele a subscrição, enquanto a primeira chamada ao gateway ainda pode estar em execução.
- Se a primeira chamada externa responder depois desse descarte, `pedirReferenciaAoGateway()` grava a referência externa sem voltar a verificar sob lock se o pagamento continua pendente e se a subscrição continua válida. O primeiro pedido pode assim devolver uma referência que já está expirada localmente, enquanto o segundo pedido criou outra cobrança.
- A reconciliação diária/ periódica tem um caminho semelhante: `descartarPagamentosSemReferencia()` selecciona pagamentos pendentes sem referência com mais de 15 minutos e actualiza pagamento/subscrição sem uma transacção com locks e sem uma condição atómica que volte a confirmar a ausência de referência e o estado pendente. Pode concorrer com uma chamada externa demorada.

**Impacto possível:** referências externas duplicadas ou uma referência entregue ao cliente depois de o pagamento ter sido invalidado localmente. Se houver pagamento efectivo numa referência já descartada, o webhook será recusado pela regra de estado e exigirá intervenção manual. A leitura estática confirma a janela de corrida, mas não demonstra que tenha ocorrido em produção nem que o gateway ultrapasse efectivamente os tempos configurados.

**Correcção recomendada — não implementada nesta auditoria:**
1. Modelar a preparação como estado explícito (por exemplo, `a_preparar`) com `lease_expires_at`, identificador/versão da operação e heartbeat; não inferir que um processo morreu apenas pela idade do registo.
2. Antes de gravar/devolver a referência, reler pagamento e subscrição sob lock e confirmar que a operação/versão continua a ser a proprietária da preparação e que o pagamento continua elegível.
3. Tornar a expiração/recolha atómica: transacção, locks em ordem consistente e revalidação de `estado = pendente` e `referencia_externa IS NULL` imediatamente antes da alteração.
4. Quando o gateway já criou uma referência mas a operação perdeu a lease, tentar cancelar a referência remota e registar falha de cancelamento para reconciliação; nunca apresentar a referência ao cliente sem confirmar o estado local.
5. Cobrir com testes concorrentes MySQL/processos independentes: gateway lento além do timeout de preparação, segundo pedido simultâneo, job de reconciliação durante a chamada, resposta tardia, cancelamento remoto falhado e webhook recebido para referência invalidada.

**Estado:** risco P2 documentado por leitura estática; código não alterado; nenhum teste executado nesta revisão. A duração/timeout real das chamadas ao gateway e a ocorrência em produção não foram verificados.



#### Auditoria complementar — referência criada no fornecedor sem persistência local (30/12/2026)

**P2 — recuperação incompleta de referências externas órfãs.**

Leitura estática de `SubscricaoService::pedirReferenciaAoGateway()`, `ProxyPayGateway::gerarReferencia()` e `ReconciliarPagamentosCommand`:

- A ProxyPay cria primeiro um identificador remoto em `POST /reference_ids` e regista depois a referência em `PUT /references/{id}`. A operação não recebe uma chave de idempotência local que permita repetir com segurança a criação do mesmo identificador.
- Depois de o gateway devolver a referência, `pedirReferenciaAoGateway()` grava `referencia_externa` e `payload_bruto` no pagamento. Se essa gravação falhar, o método regista um evento crítico e expira o pagamento local.
- O registo de erro conserva o ID do pagamento e a indicação de que existia uma referência, mas não conserva a referência externa nem uma tarefa durável com dados suficientes para cancelar/reconciliar essa referência.
- A rotina `subscricoes:reconciliar` repete cancelamentos remotos apenas quando `cancelamento_remoto_pendente=true` e `referencia_externa` está preenchida. A detecção de pagamentos sem referência olha apenas para pagamentos ainda pendentes; o pagamento que foi expirado no catch deixa de entrar nesse detector.
- Se o pedido HTTP ao fornecedor terminar por timeout depois de a ProxyPay ter criado a referência, mas antes de a aplicação receber a resposta, a aplicação também pode não conhecer o identificador remoto. A leitura não encontrou uma consulta independente ao fornecedor que permita procurar a referência por `pagamento_id`/custom field.

**Impacto possível:** referência activa no fornecedor sem ligação recuperável à linha local; pode ficar pagável sem que a aplicação consiga associar automaticamente o pagamento ou cancelar a cobrança. A ocorrência em produção não foi comprovada.

**Correcção recomendada — não implementada:**
1. Criar uma operação de cobrança durável antes da chamada externa, com identificador interno imutável e estado explícito.
2. Quando suportado pelo fornecedor, usar chave de idempotência/campo de correlação e guardar a resposta remota numa tabela de operações/outbox separada, sem depender de uma única gravação no registo de pagamento.
3. Se a resposta remota chegar e a persistência principal falhar, manter uma tarefa de compensação durável que tente cancelar a referência e registe o resultado; não marcar a operação como definitivamente descartada.
4. Definir reconciliação independente fornecedor→BD, pesquisando operações pelo identificador de correlação. Se a API não permitir essa pesquisa, documentar o procedimento operacional e alertar para referências órfãs.
5. Adicionar testes de falha entre a criação remota e a persistência local, timeout depois de criação remota, falha de cancelamento e recuperação após reinício do worker.

**Estado:** lacuna de recuperabilidade P2 identificada por leitura estática; código não alterado; nenhum teste executado nesta revisão. Não foi verificado se a conta/API ProxyPay disponibiliza endpoint de pesquisa por custom field ou mecanismo de idempotência.




#### Auditoria complementar — integridade do registo financeiro e reembolsos (30/12/2026)

**Salvaguardas confirmadas por leitura estática:**
- A migration de `pagamentos` define `referencia_externa` como única (nullable), associa pagamento a empresa e subscrição, guarda `valor` em DECIMAL(12,2), moeda de três caracteres, estado, payload, expiração, confirmação e operador.
- `PagamentoService::confirmar()` valida o valor recebido em unidades menores (sem comparação float), bloqueia o pagamento, subscrição e empresa, e devolve sem nova extensão se o pagamento já estiver confirmado.
- A migration de `webhook_eventos` define `chave_evento` SHA-256 única, com gateway, referência, valor, corpo bruto, estado e contadores. O controller/inbox persiste o evento antes de o processamento assíncrono.
- A chave de webhook deduplica reenvios com o mesmo gateway e corpo bruto. Alterações semânticas no corpo podem originar eventos distintos, mas a confirmação do pagamento continua protegida pelo lock e pelo estado confirmado.
- A criação do pagamento guarda valor/moeda e o payload da referência; não foi encontrado, nas pesquisas de escrita efectuadas, um fluxo normal que altere o valor de um pagamento depois de criado.

**P2 — ausência de trilho de reembolso/estorno identificado:**
- A pesquisa estática do módulo Subscrições (serviços, comandos, modelos, gateway e rotas pesquisadas) não identificou entidade/estado de reembolso, operação de estorno total/parcial, registo de motivo/operador, nem reconciliação do resultado de um reembolso com o fornecedor.
- A ProxyPayGateway implementa criação e cancelamento de referências, mas não foi encontrado método de reembolso de pagamento liquidado. Cancelar uma referência ainda pagável não equivale a devolver fundos já recebidos.
- Não foi identificado mecanismo de ajuste da subscrição ou do saldo contratual após um reembolso.
- Isto é uma lacuna funcional/documental da pesquisa efectuada, não prova de que não exista procedimento externo/manual fora do repositório.

**Recomendação — não implementada:**
1. Definir a política comercial/legal de reembolso e os casos em que a devolução é permitida.
2. Criar registo imutável de reembolso ligado ao pagamento original, com montante, moeda, motivo, operador, timestamps, estado e referência do fornecedor.
3. Distinguir claramente cancelamento de referência, pagamento liquidado, reembolso solicitado, reembolso confirmado e reembolso falhado.
4. Não apagar nem alterar o pagamento original para simular uma devolução; manter eventos financeiros separados e auditáveis.
5. Se o fornecedor não suportar reembolso por API, permitir registo manual com comprovativo e reconciliação independente.
6. Definir como o reembolso afecta a subscrição (sem alteração, crédito futuro, redução de período ou encerramento), sem inferir automaticamente uma regra.
7. Cobrir reembolsos parciais, duplicados, falhados, confirmação tardia e concorrência com renovação.

**Ponto de endurecimento P2 — imutabilidade financeira não imposta no modelo:**
- `Pagamento::$fillable` inclui `valor`, `moeda`, `empresa_id`, `subscricao_id` e `gateway`; o modelo não apresenta mutators/guards que impeçam alterações depois da criação.
- Nas pesquisas de referências efectuadas, o fluxo normal de criação define esses dados e a confirmação apenas altera estado, timestamps, operador e payload. Não foi encontrado caminho normal que altere valor/moeda após a criação.
- Ainda assim, a imutabilidade depende da disciplina dos chamadores e não de uma regra central do modelo/BD. Um futuro controller, comando ou serviço pode alterar dados contratuais de um pagamento existente sem deixar histórico específico da alteração.
- Recomenda-se separar dados de criação imutáveis dos campos de ciclo de vida, restringir actualizações a métodos de domínio e registar correcções por lançamentos/eventos compensatórios, nunca por edição silenciosa do montante original.

**Cobertura e limites desta verificação:**
- Não foi executada suite de testes nesta revisão.
- A pesquisa de código não é prova formal de inexistência de funcionalidades externas ou procedimentos manuais.
- A API ProxyPay consultada no código não foi testada contra credenciais/conta real; não se confirmou se a conta disponibiliza endpoint de reembolso ou consulta independente de operações.
- Os valores persistidos na base de dados de staging/produção e a existência de alterações manuais não foram verificados.

**Estado:** salvaguardas de confirmação e deduplicação documentadas; lacuna de reembolso e ausência de imutabilidade estrutural documentadas como riscos a tratar. Código funcional não alterado.



#### Auditoria complementar — integração fiscal das cobranças de subscrição (30/12/2026)

**P1/P2 — integração entre pagamento de subscrição e documento fiscal não demonstrada.**

Foi pesquisado o módulo `Modules/Subscricoes` por referências ao contrato `FaturacaoGateway`, fachada `FaturacaoGatewayService`, operações `emitirFatura()`/ `emitirRecibo()` e criação directa de recibos. Não foi encontrado consumidor do gateway fiscal nem ligação explícita entre a confirmação de um pagamento de subscrição e a emissão/associação de um documento fiscal.

Em contraste, o módulo Faturação disponibiliza uma API pública estável (`FaturacaoGateway`) para os módulos consumidores emitirem facturas e recibos através dos serviços fiscais centrais. O contrato exige valores decimais em texto ou inteiros, evitando floats, e mantém regras fiscais, numeração, assinatura, limites e imutabilidade dentro de Faturação.

**O que se pode afirmar:** a integração automática entre a liquidação de subscrições e a emissão fiscal não foi localizada na pesquisa estática. A tabela `pagamentos` do módulo Subscrições é um registo operacional de cobrança ao gateway, não é por si só um documento fiscal AGT.

**O que não se pode concluir:** sem confirmar o enquadramento fiscal da entidade que vende o SaaS, regime de IVA, modelo de facturação, eventual emissão externa e procedimentos contabilísticos, não se pode declarar que cada confirmação de pagamento tenha obrigatoriamente de gerar um recibo/factura específico nem classificar a ausência como incumprimento fiscal confirmado.

**Risco funcional/contabilístico:** se a empresa operadora do SaaS deve emitir documentos fiscais no próprio sistema, os pagamentos confirmados podem ficar sem ligação rastreável ao documento fiscal correspondente. A reconciliação entre receita recebida, documento emitido, cliente fiscal e período contabilístico torna-se manual ou externa.

**Recomendação — não implementada:**
1. Confirmar com contabilista/consultor fiscal e documentação aplicável qual o documento devido para venda/renovação do serviço SaaS, em que momento e em que regime.
2. Definir o cliente fiscal da operadora SaaS (não confundir com a empresa tenant pagadora), dados fiscais, moeda, preço com/sem IVA e tratamento de descontos/ajustes.
3. Se a emissão for interna, integrar exclusivamente através de `FaturacaoGateway`, nunca escrever directamente nas tabelas fiscais nem duplicar assinatura/numeração.
4. Associar cada pagamento confirmado ao documento fiscal e à linha/serviço vendido, com chave idempotente; uma repetição de webhook não pode emitir um segundo documento.
5. Tratar separadamente reembolsos, notas de crédito, pagamentos parciais, falhas de emissão e reconciliação posterior; não reverter um pagamento confirmado apenas porque a emissão fiscal falhou.
6. Se a emissão for externa, guardar referência verificável do documento externo, estado, data, valor, moeda e evidência de reconciliação.
7. Acrescentar testes para confirmação repetida, falha após confirmação financeira, recuperação da emissão e correspondência exacta entre pagamento e documento.

**Estado:** ausência de integração encontrada por pesquisa estática no módulo Subscrições; enquadramento fiscal e procedimento externo não verificados. Código funcional não alterado; nenhum teste executado nesta revisão.



#### Decisão de produto — facturação das subscrições no próprio SaaS

Em 2026-12-30, foi confirmado pelo responsável do produto que as próprias subscrições do SaaS devem ser facturadas **dentro do mesmo SaaS**, usando o módulo central Faturação. Não se pretende depender de um sistema externo para essa emissão.

A decisão fixa o destino funcional, mas não autoriza ainda a implementação: é necessário resolver a separação entre emitente da plataforma e adquirente tenant.

**Auditoria da separação actual:**
- `Core\Empresa` representa explicitamente uma empresa/inquilino da plataforma; guarda nome legal/comercial, NIF, registo comercial, regime fiscal e morada.
- `Faturacao\Cliente` pertence a uma empresa através de `empresa_id`; os clientes fiscais de cada tenant são isolados por essa empresa.
- `SnapshotFiscalDocumento` obtém o emitente a partir de `Empresa::findOrFail(documento.empresa_id)` e congela os dados fiscais dessa empresa. O adquirente é o `Cliente` da mesma empresa.
- `FaturacaoGateway` recebe uma entidade `Empresa` e um `Cliente`; a emissão fiscal opera, portanto, no contexto de uma empresa emitente e dos seus clientes.
- `Subscricao` e `Pagamento` usam `empresa_id` para identificar o tenant que compra/paga a subscrição. A confirmação activa a subscrição e actualiza o acesso desse tenant.
- Na pesquisa estática efectuada não foi encontrada uma entidade/configuração explícita de empresa operadora central, nem uma ligação entre o pagamento de subscrição e um adquirente fiscal criado no cadastro de clientes da empresa emitente.

**Conclusão arquitectural:** não se deve emitir a factura da subscrição usando a própria empresa tenant como emitente. Isso inverteria os papéis: o tenant é o adquirente do serviço SaaS, enquanto a entidade que explora/comercializa a plataforma é o emitente. Também não se deve criar clientes fiscais do operador dentro do cadastro de cada tenant, pois isso misturaria fronteiras de tenancy e dados fiscais.

**Ponto de desenho ainda em aberto:** definir uma entidade de plataforma/operadora com identidade fiscal própria e acesso estritamente administrativo, ou um tenant reservado e formalmente identificado para esse fim, com salvaguardas que impeçam a sua utilização como tenant normal. A solução escolhida deve garantir:
1. Um único emitente fiscal da operadora, com NIF, nome legal, regime, endereço e configuração fiscal próprios.
2. Um adquirente `Cliente` por empresa tenant pagadora, guardado no contexto da empresa emitente da operadora e ligado de forma inequívoca ao `empresa_id` tenant de origem.
3. Separação explícita entre `empresa_emitente_id` e `empresa_adquirente_id`/tenant facturado; não reutilizar o mesmo `empresa_id` para ambos.
4. Isolamento de leitura/escrita: Administradores tenant não podem consultar nem alterar o cadastro fiscal central da operadora ou documentos de outros tenants.
5. Snapshots fiscais imutáveis que preservem emitente e adquirente no momento da emissão.
6. Ligação idempotente pagamento→documento fiscal, com estado de emissão e reconciliação; falha fiscal não deve desfazer o recebimento confirmado.
7. Tratamento de alteração de NIF/nome do tenant, mudança de plano/módulos, renovações, pagamentos parciais, notas de crédito e reembolsos sem reescrever documentos históricos.
8. Testes de isolamento cruzado, emissão repetida, concorrência, recuperação após falha e consistência dos dois IDs de empresa.

**Estado:** decisão de produto confirmada; incompatibilidade de contexto identificada por leitura estática; desenho de entidade/plataforma e mapeamento fiscal ainda pendentes. Nenhum código funcional ou teste foi alterado/executado nesta etapa.


#### Auditoria complementar — identidade fiscal da operadora e fronteira com superadministradores (30/12/2026)

**Resultado da leitura estática de `main`:**

- `RegistoEmpresaService::registar()` cria uma nova linha em `empresas`, cria o primeiro `User` com esse `empresa_id`, provisiona o papel `Administrador` e activa os serviços escolhidos. O fluxo é o registo de um tenant cliente; não cria uma empresa central da plataforma.
- `Empresa` documenta-se como o topo da hierarquia de tenancy e guarda os dados legais/fiscais do próprio tenant (`nome_legal`, `nif`, `regime_fiscal`, morada, etc.). A migration de `empresas` torna o NIF único e mantém estado de subscrição/configurações por empresa.
- `User::ehSuperAdminDaPlataforma()` exige simultaneamente `is_super_admin=true` e `empresa_id=null`. O campo não é mass assignable, deliberadamente, para evitar escalada por atribuição em massa. O superadministrador é, portanto, uma identidade de autorização global sem empresa associada; não é uma entidade legal nem pode servir, por si só, de emitente fiscal.
- `GestaoEmpresasPlataformaController` permite ao superadministrador listar, eliminar logicamente e restaurar tenants, com auditoria. Não configura uma entidade emitente central.
- `Faturacao\\Cliente` usa `BelongsToTenant`; os clientes fiscais pertencem ao tenant que os gere. A migration de `faturas` guarda `empresa_id` (emitente) e `cliente_id` (adquirente). `SnapshotFiscalDocumento` carrega a `Empresa` pelo `empresa_id` do documento e resolve o `Cliente` no mesmo `empresa_id`; o snapshot congela os dados do emitente e adquirente dentro desse contexto.
- A pesquisa por nomes/termos de configuração como `empresa_operadora`, `plataforma` e identidade fiscal central não encontrou um registo/configuração fiscal específico da operadora. Esta é uma conclusão limitada à pesquisa estática e aos ficheiros inspeccionados, não uma prova absoluta de inexistência em todos os sistemas externos ou segredos de ambiente.

**Implicação:** criar apenas um utilizador superadministrador não resolve a emissão fiscal. Também não é seguro usar um tenant cliente como emitente nem criar/consultar clientes da operadora dentro dos cadastros fiscais dos tenants. O modelo actual associa emitente e adquirente ao mesmo `empresa_id`; a venda da subscrição exige representar duas empresas distintas: a operadora emitente e o tenant comprador.

**Direcção arquitectural recomendada para desenho (não implementada):**

1. Preferir uma identidade fiscal de operadora/plataforma explícita, separada do `User` superadministrador e dos tenants clientes. Deve conter NIF, nome legal, morada, regime e configuração fiscal próprios, com gestão apenas por capacidade administrativa de plataforma.
2. Avaliar formalmente se o motor Faturação pode suportar um contexto de emissão da operadora sem relaxar globalmente `BelongsToTenant`. Não introduzir excepções genéricas de `withoutGlobalScopes()` para os utilizadores tenant.
3. Guardar o tenant comprador como adquirente fiscal sob o contexto da operadora, mantendo uma referência imutável e inequívoca ao `empresa_id` de origem. A relação não deve transformar o tenant comprador num emitente nem permitir acesso cruzado ao cadastro central.
4. Separar no modelo de cobrança os identificadores do emitente e do tenant facturado; o `empresa_id` actual de `Pagamento`/`Subscricao` identifica o tenant comprador e não deve ser reinterpretado como empresa emitente.
5. Definir uma fronteira de autorização própria para documentos da operadora: superadministrador activo, auditoria de todas as operações e negação explícita a administradores tenant.
6. Preservar snapshots fiscais e históricos. Mudanças posteriores no NIF/nome do tenant ou da operadora não podem reescrever documentos já emitidos.
7. Só depois do desenho aprovado, implementar a ligação idempotente entre pagamento confirmado e documento fiscal via `FaturacaoGateway`, com recuperação de falhas e testes de isolamento entre operadora e tenants.

**Decisão pendente:** escolher entre entidade de plataforma dedicada ou tenant reservado formalmente protegido. A leitura actual favorece uma entidade de operadora explícita porque evita fingir que a plataforma é um cliente normal e evita conceder ao tenant reservado um ciclo de subscrição comercial. A decisão deve considerar o impacto no motor fiscal, nas séries, nos relatórios e no SAF-T antes de qualquer migração.

**Estado:** superadministrador global existe; identidade fiscal central da operadora não foi localizada; o modelo actual de Faturação está centrado num único `empresa_id` para emitente e adquirente. Auditoria estática concluída para os ficheiros indicados. Nenhum código funcional foi alterado e nenhum teste foi executado nesta etapa.


#### Auditoria complementar — impacto no motor fiscal, séries e controlo de emissão (30/12/2026)

A leitura adicional do motor Faturação mostra que a separação da operadora não é apenas um problema de cadastro do adquirente:

- `FaturaService::criarRascunhoTipo()` recebe `Empresa` e `Cliente`, exige que `cliente.empresa_id === empresa.id` e chama `GuardaEmissao::garantirTenant(empresa.id)`. O modelo de criação assume explicitamente um único contexto empresarial.
- `FaturaService::emitir()` chama `GuardaEmissao::garantir(empresa_id)` e `garantirLimiteMensalFaturas(empresa_id)`. A emissão depende do estado de subscrição e das quotas da `Empresa`, além das regras fiscais e de comunicação AGT.
- `GuardaEmissao::garantir()` recusa emissão se a empresa não puder emitir por estado de subscrição; a regra é central e não deve ser contornada por um chamador de Subscrições.
- `ConfiguracaoFiscalEmpresa::obter()` lê as preferências fiscais de `empresas.configuracoes.faturacao`; `EmpresaController::atualizar()` permite a alteração dessas preferências pelo administrador do próprio tenant, com auditoria. Não existe neste fluxo uma configuração de operadora com autorização administrativa própria.
- `Serie` usa `BelongsToTenant`; a tabela `series` tem `empresa_id` e unicidade por empresa, tipo de documento, ano e prefixo. `NumeracaoService` gera/obtém séries por `empresa_id`, e a cadeia de hash é vinculada à série. Logo, a identidade da operadora tem de ser estável também para séries, numeração, chaves, cadeia fiscal, relatórios e SAF-T.
- `TenantScope` é fail-closed sem tenant ou bypass explícito; `BelongsToTenant` força `empresa_id` do tenant activo na criação e impede alteração posterior do proprietário. Não se deve remover globalmente estas garantias para facilitar a emissão da plataforma.

**Consequência para as duas opções de desenho:**

1. **Entidade de operadora dedicada (preferível do ponto de vista do domínio):** representa correctamente a pessoa colectiva que vende o SaaS, separada de `Empresa`/tenant. Porém, exige uma evolução explícita do contrato fiscal e dos documentos/séries para aceitar um contexto de emitente que não seja tenant, mantendo isolamento e integridade referencial. Não basta criar uma tabela e passar o ID actual ao gateway.
2. **Tenant reservado como operadora (menor alteração inicial, maior dívida semântica):** encaixa no contrato actual `Empresa`/`FaturacaoGateway` e reutiliza séries e snapshots, mas passa a ser uma excepção de tenancy. Teria de ser criado apenas por operação de plataforma, nunca pelo registo público, identificado por tipo imutável, excluído dos planos e listagens normais, com configuração fiscal só para superadministradores e protecção contra eliminação/suspensão. Além disso, o fluxo actual `GuardaEmissao` exige subscrição activa e aplica quotas; seria necessário definir um modo de emissão da operadora explícito e auditado, sem criar uma subscrição fictícia nem abrir uma excepção genérica.

**Recomendação actualizada:** não escolher tenant reservado apenas por ser a opção mais rápida. Primeiro desenhar um contexto de emissão da plataforma no contrato do módulo Faturação, com emitente próprio, adquirente tenant e duas identidades independentes. Só se uma análise de impacto provar que a entidade dedicada causa uma refatoração fiscal desproporcionada deverá ser considerada a alternativa do tenant reservado, sempre com um tipo/estado de operadora explícito e guardas centralizadas.

**Estado:** impacto adicional confirmado por leitura estática de `FaturaService`, `GuardaEmissao`, `ConfiguracaoFiscalEmpresa`, `EmpresaController`, `Serie`, `NumeracaoService`, `TenantScope` e `BelongsToTenant`. Nenhuma alteração funcional ou teste executado.


#### Auditoria complementar — séries AGT, chaves de assinatura e SAF-T da operadora (30/12/2026)

**Chaves e assinatura documental**

- `AssinaturaFiscalService::assinarEEmitir()` obtém o `empresa_id` do próprio documento, resolve a chave privada por NIF da `Empresa` (`{FATURACAO_CHAVES_DIR}/{NIF}.pem`) e arquiva a chave pública/fingerprint por `empresa_id + versão` em `faturacao_chaves_publicas`.
- A chave genérica só é aceite em `local`/`testing` e com AGT desligada. Em produção, um documento sem chave privada própria da empresa não é assinado. A chave histórica usada no documento é recuperada pela combinação empresa/versão; não se deve substituir por uma chave actual após rotação.
- `AgtSerieService::solicitar()` usa o NIF da `Empresa` no pedido à AGT e assina a requisição com contexto de `empresa_id`. As séries autorizadas ficam ligadas à empresa, tipo, ano, estabelecimento, contingência e intervalo de numeração.
- A documentação H10 mantém explicitamente em aberto a questão normativa: se a chave documental pertence ao produtor do software ou à empresa emitente, bem como o processo de provisionamento/rotação e comunicação à AGT. A implementação actual por NIF/empresa não resolve essa dúvida legal/técnica nem prova homologação.

**SAF-T e arquivo**

- `SafTExportController` só aceita utilizador com `empresa_id`; lista, despacha e descarrega ficheiros no caminho privado `faturacao/saft/{empresa_id}` e exige metadados de exportação validada/XSD.
- `GerarSafTJob` recebe uma `Empresa`; `SafTExportService` reconstrói emitente, clientes, produtos e documentos a partir dos snapshots do período e filtra as consultas por `empresa_id` explícito.
- A validação prévia e a verificação de assinaturas consultam a chave pública histórica da empresa e versão exactas. A exportação permanece provisória/bloqueada conforme as salvaguardas já documentadas; não declarar SAF-T homologado.
- O comando `faturacao:verificar-cadeia` admite verificar todas as empresas ou uma empresa específica, mas é um comando de auditoria operacional, não uma interface de exportação global para tenants.

**Impacto para a operadora:** uma entidade de operadora separada de `Empresa` não pode ser passada directamente aos serviços actuais, que recebem `Empresa` e resolvem NIF, chave, série, snapshots e SAF-T através do `empresa_id`. É necessário decidir formalmente o âmbito da chave com a AGT antes de duplicar ou alterar o esquema actual. Se a chave for do produtor do software, não se deve criar uma chave por tenant por conveniência; se for do emitente, a operadora terá de possuir o seu próprio registo, chave, versões e séries. Esta decisão não pode ser inferida apenas pelo código.

**Requisitos mínimos para o desenho técnico posterior:**

1. Um identificador estável para o emitente operadora, independente do utilizador superadministrador e do tenant comprador.
2. Séries próprias da operadora, separadas das séries de cada cliente, sem reutilização de códigos, intervalos ou estabelecimentos.
3. Cofre/arquivo de chaves com âmbito definido pela norma AGT, versões imutáveis, controlo de acesso e auditoria; nunca expor chave privada em configuração acessível a tenants.
4. Snapshots com emitente operadora e adquirente tenant distintos, sem quebrar a integridade histórica nem as consultas isoladas por tenant.
5. SAF-T/relatórios de operadora com âmbito próprio e acesso exclusivo à plataforma, sem ampliar os endpoints actuais que inferem empresa pelo utilizador.
6. Ligação idempotente pagamento confirmado → documento fiscal, com reconciliação de falhas e preservação de pagamento/documento original.
7. Testes negativos: tenant A não consulta documentos, séries, chaves públicas ou SAF-T da operadora nem de tenant B; superadmin sem autorização específica também não acede a chave privada.

**Questões externas bloqueantes:** confirmação escrita/HML da AGT sobre titularidade da chave documental, assinatura da requisição de séries, NIF/identidade do emitente e formato/obrigação SAF-T aplicável à operadora que presta o SaaS. A existência de um software SaaS e de um superadmin não determina, por si só, o regime fiscal da pessoa colectiva operadora.

**Estado:** dependências por empresa confirmadas na leitura estática de `AssinaturaFiscalService`, `AgtSerieService`, `SafTExportController`, `SafTExportService`, `SafTPreValidacao`, `GerarSafTJob`, `docs/CHAVES.md` e `docs/homologacao-agt.md`. O âmbito normativo da chave continua pendente. Nenhum código funcional foi alterado; testes não executados nesta etapa.


#### Auditoria complementar — séries AGT, chaves documentais, SAF-T e relatórios da operadora (30/12/2026)

**1. Chaves de assinatura: separação em dois domínios**

- `AssinaturaFiscalService` resolve a chave privada documental por NIF da `Empresa`: `{FATURACAO_CHAVES_DIR}/{NIF}.pem`. Em produção, não usa a chave genérica se a chave por emitente não existir.
- A chave pública histórica é arquivada em `faturacao_chaves_publicas` com `empresa_id + versao` únicos e fingerprint imutável. A verificação do SAF-T recupera a chave pela empresa e versão exactas do documento.
- A chave do software/produtor é distinta (`FATURACAO_AGT_CHAVE_SOFTWARE`) e assina `softwareInfo` dos pedidos à AGT. As credenciais de acesso AGT, identificação do produto, número de validação e NIF do produtor são configuração global do software, não a chave do emitente.
- A documentação de chaves explicita uma chave por empresa e proíbe partilha entre empresas. Portanto, a operadora precisa de uma chave documental própria e de arquivo público/histórico próprio. Não se deve reutilizar a chave privada de um tenant nem confundir a chave documental da operadora com a chave do produtor de software.
- A titularidade normativa e o provisionamento das chaves documentais face às chaves do produtor/AGT continuam assinalados como pendentes de confirmação na homologação (H10). Não assumir que o desenho técnico resolve a interpretação jurídica.

**2. Séries e comunicação com a AGT**

- `Serie` pertence a uma `Empresa`; as séries são identificadas por `empresa_id`, tipo, ano, prefixo/código AGT e estabelecimento. `NumeracaoService` consulta e avança séries por `empresa_id`.
- `AgtSerieService::solicitar()` constrói o pedido com `taxRegistrationNumber = Empresa.nif`, estabelecimento e tipo/ano; assina a requisição com a assinatura de software configurada e guarda a série sob o `empresa_id` da empresa emitente.
- A operadora necessita de séries próprias, associadas ao seu NIF e estabelecimentos, e de um fluxo de solicitação/renovação autorizado. As séries dos tenants não podem ser usadas para facturas de subscrição da operadora.
- As credenciais de acesso AGT e a chave de software são comuns à instalação do produtor; não devem ser duplicadas por tenant sem fundamento na especificação AGT. Já NIF, série, estabelecimento e chave documental são do emitente.

**3. SAF-T e pré-validação**

- `SafTExportService::gerar(Empresa, inicio, fim)` usa os dados fiscais da empresa como cabeçalho/emitente e os snapshots imutáveis como dados históricos. Se um período contiver snapshots com emitentes diferentes, a exportação é bloqueada.
- `SafTPreValidacao` valida documentos, cadeia, assinaturas e snapshots filtrando por `empresa_id`. `GerarSafTJob` recebe a `Empresa`, publica em `faturacao/saft/{empresa_id}` e inclui esse ID na metadata. O controller web actual deriva a empresa exclusivamente do `user.empresa_id`, pelo que superadministradores sem empresa não conseguem iniciar ou descarregar o SAF-T pelo fluxo normal.
- A exportação da operadora terá de ter contexto próprio de autorização, geração, armazenamento, auditoria e recuperação. Não se deve permitir que um administrador tenant seleccione o ID da operadora nem que o superadministrador tenha de fingir ser membro do tenant.
- O SAF-T continua explicitamente provisório/não certificado; os achados descrevem o acoplamento actual, não declaram aptidão para submissão.

**4. Relatórios e documentos**

A pesquisa estática encontrou no SAF-T uma fronteira explícita por empresa e armazenamento separado por ID. Não foi feita nesta etapa uma auditoria exaustiva de todos os relatórios financeiros, dashboards, exportações e endpoints de download; não declarar essa área globalmente coberta. A próxima revisão deve inventariar os relatórios e confirmar que a operadora só agrega documentos próprios, sem incluir pagamentos/receitas dos tenants como se fossem facturação da operadora.

**Matriz de identidade resultante:**

| Elemento | Âmbito actual | Tratamento necessário para operadora |
|---|---|---|
| NIF/nome/morada do emitente | `Empresa` tenant | Identidade legal própria da operadora |
| Cliente/adquirente | Cliente do mesmo `empresa_id` | Tenant comprador, referenciado sem abrir o cadastro do tenant |
| Chave privada documental | Por NIF de empresa | Chave própria da operadora |
| Arquivo de chaves públicas | `empresa_id + versão` | Histórico próprio e imutável da operadora |
| Séries AGT | `empresa_id` + tipo/ano/estabelecimento | Séries solicitadas para o NIF da operadora |
| Credenciais/chave de software AGT | Globais da instalação/produtor | Manter separadas da identidade documental do emitente |
| SAF-T | Empresa + snapshots + pasta por ID | Exportação autorizada da operadora e só dos seus documentos |
| Estado/quota de emissão | Subscrição/limites da Empresa | Regra explícita de emissão da plataforma, sem subscrição fictícia |

**Conclusão:** a opção de entidade de operadora dedicada continua a ser a mais correcta semanticamente, mas requer que o contrato de emissão, séries, arquivo de chaves, SAF-T e autorização aceitem uma identidade de emitente que não é tenant cliente. Um tenant reservado reutilizaria melhor o motor actual, mas teria de ser uma excepção de plataforma protegida em todos estes fluxos; não é uma solução apenas de configuração.

**Estado:** leitura estática dos serviços de assinatura, arquivo de chaves, pedido de séries AGT, exportação/pré-validação SAF-T, job e controller web concluída. Relatórios financeiros gerais ainda não auditados. Nenhum código funcional alterado e nenhum teste executado nesta etapa.


#### Auditoria complementar — dashboards, relatórios e visibilidade financeira das subscrições (30/12/2026)

**1. Dashboard Core (`PainelController`)**

- O dashboard obtém a empresa exclusivamente de `auth()->user()->empresa`. Se existir empresa, os KPIs de facturação consultam `Fatura` no tenant corrente, estado `emitida` e período mensal; as facturas recentes também usam o tenant scope. Os pedidos e sessões seguem a mesma lógica de contexto empresarial.
- Se não existir empresa (conta de superadmin/plataforma), os KPIs permanecem no valor neutro `—`/"Dados indisponíveis", as listas ficam vazias e não há agregação de dados de tenants. Isto é uma protecção útil contra mistura de dados, mas significa que o painel actual não apresenta receita da operadora nem pagamentos de subscrições.
- A view usa `$tem = fn (...) => ! $empresa || ...`; por isso a conta sem empresa considera todos os serviços visíveis para efeitos de apresentação. O botão "Nova fatura" pode aparecer se a rota existir, apesar de o superadmin não ter contexto de tenant para emitir uma factura normal. A rota de negócio continua sujeita a middleware de tenant/subscrição. Rever a UX do painel de plataforma para não sugerir uma acção indisponível e, futuramente, mostrar indicadores próprios da operadora em área separada.
- O KPI "Faturado este mês" soma `Fatura.valor_total` emitida; não é uma métrica de dinheiro recebido nem de receita contabilística. Não deve ser reutilizado como total de pagamentos ProxyPay/subscrições.

**2. Subscrições e pagamentos**

- As rotas web de Subscrições estão sob `auth` + `tenant`; destinam-se ao tenant cliente: consultar planos, iniciar subscrição, gerir renovação e consultar o seu pagamento pendente. Não foi encontrado dashboard global nem endpoint web de listagem de pagamentos para superadministradores.
- `Pagamento` e `Subscricao` usam `BelongsToTenant`; `Pagamento.empresa_id` identifica o tenant comprador. O `PagamentoService::confirmar()` usa `semTenant()` de forma explícita para processar webhook/manual, bloqueia confirmação duplicada sob lock e activa a subscrição do tenant. O bypass é interno ao serviço e não constitui um relatório autorizado para a plataforma.
- O controller web de Subscrições não mostra valores globais. A confirmação manual está documentada como comando operacional e não como interface de relatório; a pesquisa desta etapa não encontrou um painel financeiro de operador.
- Assim, os pagamentos confirmados são a fonte operacional para conciliação de cobranças, mas não são por si só documentos fiscais nem um relatório de receita. A futura área de operador deve distinguir referências criadas, pagamentos pendentes, confirmados, falhados, expirados, cancelamentos e reembolsos; usar valores em AOA por moeda/estado/data; e ligar cada pagamento ao documento emitido pela Faturação, sem somar valores duplicados.

**3. Relatórios e exportações encontrados**

- A auditoria identificou relatório/exportação de stock no Armazém, mas não é um relatório financeiro da operadora: ambos filtram explicitamente por `request.user()->empresa_id` e aplicam o mesmo filtro ao armazém/produto.
- O SAF-T já foi auditado separadamente: é por emitente/empresa, snapshots e pasta por `empresa_id`, e não deve ser tratado como relatório agregado da plataforma.
- A pesquisa estática por controllers/serviços de relatórios financeiros em Faturação e Subscrições não encontrou um módulo global de relatórios de pagamentos/receita. Isto é uma conclusão limitada aos caminhos e padrões pesquisados; não equivale a uma prova de inexistência de qualquer relatório externo ou manual.

**4. Requisitos para futura área financeira da operadora (não implementados)**

1. Criar área de plataforma dedicada, acessível apenas a superadministradores activos, fora das rotas tenant de negócio; manter autenticação forte, autorização de serviço e `PlatformAuditLogger`.
2. Separar métricas: cobranças emitidas pelo gateway, pagamentos confirmados, documentos fiscais emitidos, valores liquidados pelo fornecedor e reembolsos. Não chamar "receita recebida" a referências ou facturas ainda não pagas.
3. Agregar apenas `Pagamento` da subscrição SaaS, sempre com `empresa_id` do tenant comprador preservado; nunca incluir facturas/pagamentos comerciais internos dos tenants.
4. Para cada pagamento, mostrar tenant, plano/contrato vigente, módulo(s) contratados, gateway, referência, montante/moeda, timestamps, estado de reconciliação e documento fiscal associado.
5. Suportar filtros de período, estado, gateway e tenant; exportações com controlo de acesso, auditoria, limites e protecção contra fórmulas CSV.
6. Ligar o pagamento ao documento fiscal da operadora através de relação idempotente e imutável, mantendo o adquirente como tenant comprador e os snapshots fiscais do documento.
7. Não expor o `semTenant()` de processamento como padrão de consulta. Criar repositórios/serviços de plataforma com consultas explícitas, campos mínimos, paginação, auditoria e testes negativos de isolamento.

**Estado:** dashboard tenant verificado; conta superadmin não agrega dados dos tenants e não apresenta métricas da operadora; rotas web de subscrição são tenant-scoped; relatório de stock do Armazém mantém filtro de empresa; não foi localizado painel global de pagamentos/receita. Nenhum código funcional alterado e nenhum teste executado nesta etapa.


#### Auditoria do ciclo de confirmação e futura emissão fiscal da operadora (30/12/2026)

**Fluxo confirmado no código**

1. O webhook ProxyPay autenticado é persistido em `WebhookEvento`; o job `ProcessarPagamentoConfirmadoJob` transporta apenas o ID do evento e relê referência/valor/payload da inbox.
2. O job valida gateway, referência e valor e localiza o `Pagamento` pela referência dentro de `TenantManager::semTenant()`.
3. `PagamentoService::confirmar()` reabre o pagamento sob lock, rejeita estados incompatíveis, valida o montante em unidades menores, bloqueia pagamento/subscrição/empresa, marca o pagamento confirmado, activa a subscrição e actualiza serviços. A notificação por e-mail ocorre depois do commit.
4. A confirmação manual documentada usa o mesmo serviço, com operador, valor, comprovativo e justificação verificados pelo comando operacional.

**Lacuna fiscal e de integração**

- O fluxo termina com activação da subscrição e notificação. Não foi encontrada chamada a `FaturacaoGateway` em `Modules/Subscricoes`, nem criação de factura/recibo, nem relação persistida entre `Pagamento` e `Fatura`/`Recibo`.
- A fachada `FaturacaoGateway` existente exige `Empresa` emitente e `Cliente` do mesmo `empresa_id`; `FaturaService` aplica ainda o contexto/limites do emitente. Portanto, não suporta actualmente o caso plataforma-operadora como emitente e tenant como adquirente. Não se deve contornar isto com `withoutGlobalScopes()` genérico nem atribuir a factura à empresa cliente.
- O `Pagamento` contém `empresa_id` do tenant, `subscricao_id`, gateway, referência, valor, moeda, estado e datas, mas a migração consultada não define `fatura_id`, `recibo_id`, chave de idempotência fiscal nem estado de emissão fiscal. A confirmação financeira e a emissão fiscal são hoje fluxos separados.
- O serviço faz a confirmação transaccional e depois envia e-mail. Uma emissão fiscal externa ao mesmo commit não deve ser adicionada directamente no meio da transacção de confirmação: falhas do motor fiscal poderiam reverter a activação após dinheiro recebido, ou deixar documento emitido sem ligação recuperável. É necessário um mecanismo durável pós-commit/outbox e reconciliação.

**Desenho recomendado, ainda não implementado**

1. Registar a confirmação do pagamento como facto imutável e, na mesma transacção, criar uma intenção/outbox fiscal com chave única por pagamento e finalidade (por exemplo, documento inicial/recibo), estado e número de tentativas.
2. Um job idempotente consome a outbox e chama um novo contrato de integração da Faturação para contexto de operadora. O contrato deve receber identificadores explícitos de emitente-operadora e adquirente-tenant, valor/moeda, descrição/linhas, meio de pagamento e referência externa; a Faturação continua a ser a única responsável por impostos, séries, snapshots, assinatura e emissão.
3. Persistir ligação única entre pagamento e documento fiscal e permitir recuperar por chave de idempotência após timeout. Antes de repetir, consultar a ligação/documento já criado; nunca emitir uma segunda factura/recibo por reenvio do job.
4. Separar estados: pagamento confirmado, documento fiscal pendente, emitido, falhado/requer revisão e anulado/regularizado. Falha fiscal não deve apagar nem desconfirmar o pagamento; deve gerar alerta e caminho de recuperação auditado.
5. Definir com contabilista e enquadramento AGT se a operação exige factura, factura-recibo, recibo ou outro documento, quando se considera o facto tributável, e como tratar reembolsos, pagamentos parciais, estornos e taxas do gateway. Não inferir o tipo documental apenas pelo webhook.
6. A identidade fiscal da operadora deve possuir NIF, regime, endereço, estabelecimento, série AGT, chave documental e arquivo SAF-T próprios; o superadmin é apenas identidade de autorização, não emitente fiscal.

**Critérios de aceitação futuros**

- Repetição de webhook/job não cria documentos duplicados.
- Falha depois de confirmar o pagamento é recuperável sem perder activação nem emitir duplicado.
- Duas confirmações concorrentes do mesmo pagamento geram uma única intenção fiscal e um único documento.
- Pagamento do tenant A nunca fica associado ao documento de B; tenant não consegue consultar documentos da operadora ou de outro tenant.
- Operador consegue reconciliar pagamento sem documento, documento sem confirmação, valor divergente, reembolso/estorno e referência desconhecida, com trilho de auditoria.
- Testes de integração usam MySQL e simulam timeout entre emissão e persistência da ligação.

**Estado:** webhook/inbox e confirmação idempotente existentes; emissão fiscal automática e associação pagamento-documento não implementadas; contrato actual da Faturação não suporta separação emitente-operadora/adquirente-tenant. Nenhum código funcional alterado e nenhum teste executado nesta etapa.
