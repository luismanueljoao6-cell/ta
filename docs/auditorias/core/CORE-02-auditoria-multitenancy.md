# CORE-02 — Auditoria de multi-tenancy e isolamento

Base: `main` (estado revisto em 2026-12-05). Auditoria por **leitura do código** e testes
integrados em CI/Codespace. A base de dados é partilhada (coluna `empresa_id`) e essa
arquitetura foi preservada.

## O que já está correto (verificado por leitura)

- **Identificação**: `IdentificarTenant` usa a empresa do utilizador autenticado, nunca input do pedido; limpa o contexto no início e no `finally`; utilizador desativado perde a sessão; super admin fica sem tenant.
- **Leitura fail-closed**: `TenantScope` devolve `1 = 0` (e regista aviso) sem tenant e sem bypass.
- **Escrita**: `BelongsToTenant` força `empresa_id` ao do tenant, impede alterá-lo e verifica a posse em update/delete; modo `core.tenant.escritas_sem_contexto`.
- **Workers**: `TenantManager` é `scoped`; o `CoreServiceProvider` limpa tenant e team do Spatie em `JobProcessing/Processed/Failed` (exceto driver `sync`); o `NotificationProcessor` repõe o tenant anterior.
- **SQL direto**: as consultas `DB::table(...)` inspecionadas (Faturação, Atelier, Core) filtram por `empresa_id` ou por ids derivados de consultas já filtradas.
- **Ficheiros**: Faturação (`faturacao/saft/{empresa}`) e Estúdio (`estudiomusica/versoes-audio/{empresa}`) usam prefixo por empresa; os downloads validam o nome do ficheiro e/ou passam por modelos com scope.
- **Cache**: as chaves vistas incluem ids de empresa ou de entidade (`atelier:aniversario:{empresa}:{cliente}:{dia}`, `agt-enviar-{id}`, `atelier:campanha:{id}`); só `subscricoes:ultima_verificacao` é global, por ser de sistema.

## Lacunas encontradas

1. **Sem API de execução por empresa.** Só existia `semTenant()` (bypass global). Vários jobs/comandos percorrem todas as empresas inteiramente em bypass (p. ex. `VerificarAniversariosJob`, `LembretesProvaJob`, `EnviarCampanhasAgendadasJob`, `VerificarSubscricoesExpiradasJob`, `ReconciliarPagamentosCommand`). Um erro de filtro nesses fluxos não tem rede de segurança.
   **Corrigido parcialmente por domínio:** `TenantManager::comEmpresa(int, callable)` foi adotado nos jobs do Atelier que percorrem empresas (aniversários, lembretes, campanhas e reconciliação). Os processos de Subscrições e reconciliação de pagamentos continuam a usar `semTenant()` explicitamente porque são rotinas globais da plataforma sobre dados de subscrição/pagamento; não devem ser convertidos mecanicamente sem redesenhar o fluxo e os seus testes.
2. **Escritas sem contexto só avisam** fora de testes (`CORE_TENANT_ESCRITAS_SEM_CONTEXTO` = `avisar`). **Decisão pendente:** medir os avisos (o script imprime a contagem) e testar `bloquear` em staging antes de o ativar em produção. Não foi alterado o valor por omissão.
3. **Atelier — ficheiros:** as fotos de pedidos foram movidas para o disco privado `local` e caminhos `atelier/empresas/{empresa}/pedidos`; a migração verifica SHA-256 e preserva os originais para recuperação. O portfólio continua no disco `public` por desenho (conteúdo de apresentação) e a gestão administrativa filtra `empresa_id`; o prefixo por empresa no caminho pode ser melhorado separadamente, sem alterar a natureza pública dessas imagens.
4. **`withoutGlobalScopes` em operações de sistema:** revisto na CORE-07. `CampanhaReconciliador` descobre IDs/empresa por SQL e reentra em `TenantManager::comEmpresa` antes de carregar/alterar modelos. `RecoverNotificationOutbox` faz descoberta global da Outbox e métricas agregadas; para cada notificação valida `empresa_id` e entra no contexto dessa empresa antes de processar. São fluxos cross-tenant deliberados, sem expor payloads na descoberta.

## Estado atual (2026-12-05)

- Os jobs de negócio do Atelier entram no contexto da empresa. As rotinas de Subscrições/pagamentos permanecem globais por desenho; a Outbox e a reconciliação de campanhas foram revistas, com reentrada no tenant antes de ler/alterar dados de negócio.
- As fotos dos pedidos do Atelier estão privadas e isoladas por empresa; o portfólio continua público por natureza e a administração é tenant-scoped.
- A lacuna 2 permanece operacional: observar os avisos de `CORE_TENANT_ESCRITAS_SEM_CONTEXTO=avisar` em staging, corrigir todos os fluxos legítimos e só depois ativar `bloquear`. Não mudar o valor por omissão sem evidência dos logs.
- Os testes do projeto e a concorrência real em MySQL são executados nos workflows CI. Isso não substitui a validação do ambiente de destino.
- O comportamento em Octane não foi validado; Octane não está instalado no projeto.

## Reconciliação operacional (2026-12-30)

A PR #281 concluiu a integração de CSP com nonce e isolamento de política por módulo, mas não provisionou staging HTTPS nem mediu os avisos de escrita sem contexto. Assim, continuam válidos os dois critérios operacionais desta auditoria: observar `CORE_TENANT_ESCRITAS_SEM_CONTEXTO=avisar` em ambiente representativo e testar `bloquear` antes de alterar a configuração; e rever jobs, listeners, comandos e storage no ambiente de destino. Não transformar o estado de CI em evidência de isolamento operacional de produção.
