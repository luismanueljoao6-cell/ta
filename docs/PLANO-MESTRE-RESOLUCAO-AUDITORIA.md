# Documento-mestre — Âncora de auditoria e resolução do SaaS

> **Estado:** documento de controlo vivo — não é declaração de conclusão.
> **Data de consolidação:** 30/12/2026.
> **Repositório:** `luismanueljoao6-cell/ta`.
> **PR de trabalho:** #284 — documentação e reconciliação do estado do projecto.
> **Base funcional de referência:** `main`, salvo quando uma secção identifica explicitamente uma branch/PR.
> **Documento de evidência detalhada:** [`docs/estado-atual-projeto.md`](estado-atual-projeto.md).

Este documento é a âncora central para continuar as auditorias, planear correcções e provar o encerramento de cada risco. Deve ser actualizado sempre que um item muda de estado, surge evidência nova ou é tomada uma decisão de produto/arquitectura. Não substituir o histórico detalhado nem apagar achados antigos: actualizar o estado e acrescentar a evidência nova.

---

## 1. Regras de governação desta âncora

### 1.1 Estados permitidos

| Estado | Significado |
|---|---|
| **Pendente** | O problema está identificado e ainda não foi corrigido ou decidido. |
| **Em análise** | A investigação está activa; falta confirmar alcance, causa ou solução. |
| **Bloqueado** | Não pode avançar sem decisão, fornecedor, ambiente, credencial ou dependência externa. |
| **Em implementação** | Existe alteração funcional em curso, ainda sem prova final. |
| **Implementado — por validar** | A alteração existe, mas faltam testes/evidências necessários. |
| **Resolvido — verificado** | Critérios de aceitação cumpridos, testes relevantes passaram e evidência está ligada. |
| **Aceite como risco** | Decisão explícita, responsável, impacto e revisão futura documentados. |
| **Não aplicável** | Evidência demonstra que o item não se aplica; explicar porquê. |

**Regra:** uma alteração de documentação, um commit, um teste localizado ou uma revisão estática não transforma, isoladamente, um item em “Resolvido — verificado”.

### 1.2 Prioridades

- **P0 — bloqueador crítico:** risco imediato de perda de dados, exposição grave, corrupção fiscal/financeira ou impossibilidade de operação segura. Tratar antes de disponibilização relevante.
- **P1 — alto:** risco de segurança, isolamento, integridade, dinheiro, privacidade ou comportamento comercial incorrecto. Resolver antes de considerar o módulo/fluxo pronto.
- **P2 — médio:** robustez, cobertura, operação, desempenho, manutenção e recuperação. Resolver antes do lançamento geral ou por plano aprovado.
- **P3 — melhoria:** optimização e qualidade não bloqueadora, com impacto e prazo definidos.

A prioridade é uma avaliação da auditoria estática, não uma classificação automática de vulnerabilidade explorável.

### 1.3 Critérios mínimos para encerrar qualquer item

Cada item só pode ser encerrado quando existir:
1. causa e âmbito confirmados;
2. decisão de produto/arquitectura, quando necessária;
3. alteração funcional ou justificação documentada de não alteração;
4. testes unitários/feature e negativos relevantes;
5. testes de integração/concorrência quando o risco os exige;
6. CI verde no commit que contém a correcção;
7. validação MySQL real para integridade/concorrência quando aplicável;
8. evidência de staging HTTPS para fluxos dependentes de ambiente;
9. documentação, issue e matriz de riscos actualizadas;
10. revisão de regressões nos módulos consumidores.

Não declarar homologação AGT, produção, staging ou integração real com fornecedor sem prova do ambiente correspondente.

### 1.4 Regras de execução

- Preservar o que já funciona; não reescrever módulos por conveniência.
- Não duplicar regras fiscais, financeiras ou de autorização.
- Faturação continua a ser o núcleo fiscal/financeiro central.
- Não alterar documentos fiscais emitidos; corrigir por documentos rectificativos segundo as regras aplicáveis.
- Não fazer hard delete, limpeza de ficheiros, rotação de APP_KEY/chaves ou migrations destrutivas sem plano, backup, dry-run e validação.
- Não integrar PR nem fechar issue apenas porque a documentação foi actualizada.
- Não assumir que pesquisa sem resultados prova inexistência absoluta.
- Distinguir sempre evidência estática, teste automatizado, teste concorrente real, staging e produção.

---

## 2. Visão de arquitectura e decisões de produto já registadas

### 2.1 Módulos e fronteiras

Módulos identificados: **Core, Faturação, Atelier, Estúdio de Música, Armazém e Subscrições**.

- Core gere identidade, tenants, utilizadores, permissões, serviços, subscrições e mecanismos comuns.
- Faturação é o núcleo fiscal/financeiro. Outros módulos devem consumir `FaturacaoGateway`/`FaturacaoGatewayService`, sem duplicar numeração, assinatura, regras fiscais, emissão ou saldo.
- Atelier e Estúdio dependem de Faturação.
- Armazém está tecnicamente associado a Faturação, mas não tem actualmente entrada própria no enum comercial de serviços.
- Empresa é a raiz do tenant.
- O superadministrador da plataforma é uma identidade global (`is_super_admin=true`, `empresa_id=null`), não uma empresa emissora nem um Administrador de tenant.

### 2.2 Decisões confirmadas pelo proprietário do produto

1. O Administrador da empresa deve poder adicionar/remover livremente os módulos/serviços pretendidos, em vez de ficar preso a pacotes fixos.
2. A flexibilidade comercial não pode permitir acesso a módulos sem entitlement/contrato válido nem contornar pagamento.
3. A facturação das próprias subscrições do SaaS deve ocorrer dentro do mesmo SaaS, pelo módulo central Faturação, não num sistema externo.
4. Na factura da subscrição, a operadora do SaaS é a emissora e a empresa tenant é a compradora.
5. Não existe ambiente de staging HTTPS disponível neste momento.
6. A auditoria deve privilegiar análise, evidência e estabilização; não introduzir alterações funcionais sem escopo e autorização adequados.

### 2.3 Decisões ainda necessárias

- Armazém: incluído em Faturação ou módulo autónomo seleccionável/tarifável?
- Tarifário modular, moeda, periodicidade, prorrata, activação imediata ou próximo ciclo, crédito/reembolso e data efectiva de remoção.
- Dependências obrigatórias/opcionais e comportamento ao remover um módulo de que outro depende.
- Acesso a portais por token após suspensão, cancelamento ou remoção do módulo.
- Política de jobs já despachados quando o tenant/módulo é suspenso.
- Identidade fiscal e configuração AGT da operadora SaaS.
- Política de reembolsos, estornos, chargebacks e pagamentos parciais/excedentes.
- Política de retenção, anonimização, eliminação e recuperação de dados.
- Política de verificação de e-mail e 2FA obrigatório por papel.
- Política de recuperação de tenant sem Administrador activo e de break-glass para superadministradores.
- Política de encerramento comercial de tenant e liquidação de pagamentos/documentos.
- Política de acesso de módulos durante período de tolerância e após expiração.

---

## 3. Inventário mestre de trabalho

Os códigos abaixo são identificadores estáveis para acompanhamento. **Todos começam como pendentes ou por validar**, excepto quando a linha declara explicitamente que a base existente já foi confirmada. A auditoria até agora é sobretudo estática; testes citados foram localizados no repositório, mas não necessariamente executados nesta ronda.

### A. Entitlements, catálogo e ciclo de vida dos módulos

| ID | Prioridade | Estado | Achado / trabalho necessário |
|---|---:|---|---|
| MOD-01 | P1 | Pendente | `Servico` enum só contempla Faturação, Atelier e Estúdio; Armazém não é serviço seleccionável/entitlement independente. Não existe catálogo dinâmico. Desenhar catálogo extensível administrável, compatibilidade, dependências, estado de adesão e entitlement. |
| MOD-02 | P1 | Pendente | Reflectir a decisão de produto: Armazém é módulo seleccionável, com dependência técnica de Faturação. Hoje `ArmazemServiceProvider` regista o provisionador com `servico: 'faturacao'` e as rotas exigem `servico:faturacao`, pelo que qualquer empresa com Faturação recebe acesso/provisionamento do Armazém. Criar entitlement `armazem` dependente de Faturação e actualizar provisionamento, menu, rotas e testes. Tarifário modular fica em MOD-05. |
| MOD-03 | P1 | Resolvido (PR #285) | Rotas web do Armazém exigem `servico:faturacao`; teste negativo confirma bloqueio para empresa sem Faturação. Isto fecha o enforcement actual, mas não torna Armazém um serviço seleccionável independente (ver MOD-01). |
| MOD-04 | P1 | Pendente | `PagamentoService::confirmar()` reaplica serviços do snapshot antigo da subscrição/plano; pode desfazer módulos adicionados depois de iniciar pagamento/renovação. Separar acesso operacional de termos contratuais versionados. |
| MOD-05 | P1 | Pendente | Criar modelo de contrato/versão imutável com módulos, dependências, preço, moeda, ciclo, limites, vigência, aceitação, actor e ligação ao pagamento. Evitar sobrescrever combinação actual com snapshot antigo. |
| MOD-06 | P1 | Bloqueado por decisão | Definir cotação, preço por módulo, prorrata, activação, remoção, renovação, crédito e consentimento antes de implementar cobrança modular. |
| MOD-07 | P1 | Pendente | Portal tokenizado do Estúdio valida token/expiração, mas não revalida serviço nem acesso da subscrição. Decidir validade de links após cancelamento e aplicar política coerente. |
| MOD-08 | P1 | Pendente | Uniformizar enforcement em rotas, APIs, downloads, portais e jobs. Atelier/Estúdio/Faturação usam middleware explícito em rotas administrativas; não assumir que menu oculto protege URL. |
| MOD-09 | P1 | Pendente | Definir política de jobs em voo após suspensão/desactivação: concluir, cancelar ou revalidar. Cobrir SAF-T, previews, campanhas, Outbox e mensagens legadas. |
| MOD-10 | P2 | Pendente | Registar histórico append-only de adesões/desactivações/reactivações, com actor, motivo, datas efectivas e origem. `aderido_em` actual não fornece histórico completo. |
| MOD-11 | P2 | Pendente | Matriz de permissões preservadas após desactivação/reactivação. Concessões individuais podem voltar a valer após reactivação/promoção sem nova aprovação; decidir revogar/suspender/reaprovar. |
| MOD-12 | P2 | Pendente | Testes de ciclo de vida por módulo: rota web, API, menu, landing pública, portal token, download, job pendente e reactivação. |

### B. Faturação das subscrições e identidade fiscal da plataforma

| ID | Prioridade | Estado | Achado / trabalho necessário |
|---|---:|---|---|
| FISC-01 | P1 | Bloqueado por decisão | Definir identidade fiscal própria da operadora SaaS, separada de superadmin e tenant. Não foi localizada entidade emissora da plataforma no modelo actual. |
| FISC-02 | P1 | Pendente | Desenhar contexto de emissão da operadora no Faturação central sem enfraquecer `BelongsToTenant` nem permitir ao tenant escolher o emissor. |
| FISC-03 | P1 | Pendente | Criar ligação idempotente pagamento→documento fiscal, estado de emissão/erro, chave única e reconciliação. Hoje confirmar pagamento não chama `FaturacaoGateway` e Pagamento não tem ligação fiscal. |
| FISC-04 | P1 | Pendente | Resolver incompatibilidade actual do gateway: emissor e cliente são exigidos no mesmo tenant; subscrição exige operadora emissora e tenant comprador. |
| FISC-05 | P1 | Pendente | Definir séries AGT próprias da operadora, chaves documentais, arquivo de chave pública, SAF-T, autorização, storage e auditoria sem reutilizar série/chave do tenant. |
| FISC-06 | P1 | Bloqueado por decisão externa | Confirmar enquadramento legal/AGT: tipo de documento, momento de exigibilidade, taxas, regime, identidade da operadora e tratamento de reembolsos. |
| FISC-07 | P2 | Pendente | Criar dashboard financeiro da plataforma separado do dashboard tenant: cobranças gateway, pagamentos confirmados, documentos fiscais, liquidações, reembolsos e reconciliação. |
| FISC-08 | P2 | Pendente | Definir acesso do superadmin à emissão/SAF-T da operadora. O fluxo normal SAF-T deriva tenant de `user.empresa_id`; superadmin sem empresa não é emissor. |
| FISC-09 | P2 | Pendente | Garantir que falha fiscal após pagamento confirmado não apaga nem reverte o pagamento; processar por outbox/job e reconciliar pendências. |

### C. Pagamentos, ProxyPay e ciclo financeiro

| ID | Prioridade | Estado | Achado / trabalho necessário |
|---|---:|---|---|
| PAY-01 | P1 | Pendente | Implementar poller da fila persistente ProxyPay v2 (`GET /payments`) e reconhecimento após processamento (`DELETE /payments/{id}`) para recuperar eventos sem webhook. Separar esta recuperação da reconciliação de liquidação bancária/taxas, que continua sem prova independente. |
| PAY-02 | P1 | Pendente | Definir e implementar reembolso, estorno, chargeback e devolução parcial/total. DELETE de referência cancela referência, não devolve dinheiro liquidado. |
| PAY-03 | P1 | Bloqueado por decisão | Definir tratamento de pagamentos parciais/excedentes. Serviço actual exige montante exacto; parcial e excedente são rejeitados, sem acumulação nem crédito. |
| PAY-04 | P1 | Pendente | Tornar criação de referência remota recuperável/idempotente quando a referência é criada no fornecedor mas falha a gravação local. Há risco estático de referência remota órfã; não é incidente comprovado. |


### PAY-05 — acompanhamento em issue (01/01/2027)
A corrida foi formalizada na issue #294 com cenário tardio A/B, lease/token de preparação, revalidação transaccional após a resposta externa, cancelamento remoto e reconciliação durável se o cancelamento falhar. A issue inclui testes de gateway lento, expiração, webhook obsoleto e concorrência MySQL. Nenhuma correcção de código foi integrada nesta etapa.
| PAY-05 | P1 | Pendente | Corrigir corrida: `pedirReferenciaAoGateway()` grava referência sem lock/revalidar pagamento e subscrição após a chamada externa; pode gravar referência num pagamento expirado/cancelado após `descartarPreparacaoAbandonada()`. Revalidar sob lock e cancelar referência remota obsoleta. Issue #294. |
| PAY-06 | P1 | Pendente | Acrescentar reconciliação/auditoria de pagamento confirmado sem subscrição activada e vice-versa, incluindo actor, justificação e prova. |
| PAY-07 | P1 | Pendente | Fortalecer `subscricoes:reconciliar --resolver=ID`: resolução manual precisa de actor identificável, motivo, evidência e trilho auditável. |
| PAY-08 | P2 | Pendente | Definir idempotência semântica de webhook: inbox actual deduplica hash do corpo bruto; JSON semanticamente igual com serialização diferente pode criar eventos distintos. |
| PAY-09 | P2 | Pendente | Testar webhook com valor divergente, repetição semântica, falha de fila, confirmação concorrente, expiração e reactivação. |
| PAY-10 | P2 | Pendente | Definir rotação de credenciais ProxyPay, segredo separado de webhook se suportado, cancelamento e reconciliação com fornecedor. |
| PAY-11 | P2 | Pendente | Persistir imutabilidade dos campos financeiros de Pagamento após criação; fluxos normais não foram encontrados a alterá-los, mas o model permite fillable financeiro. |
| PAY-12 | P2 | Pendente | Rever divergência entre estado de Subscrição e estado_subscricao de Empresa; unificar fonte de verdade e transições. |
| PAY-13 | P2 | Pendente | Unificar cálculo de período de tolerância: TenantService começa tolerância a partir de agora, Empresa calcula a partir da expiração original. |
| PAY-14 | P2 | Pendente | Cobrir concorrência real de confirmação, renovação, cancelamento e expiração em MySQL. |
| PAY-15 | P2 | Pendente | Rever regra de emissão durante tolerância: documentação e código divergem para notas de crédito/débito; decisão fiscal/produto necessária. |

### D. Segurança, multi-tenancy e integridade relacional

| ID | Prioridade | Estado | Achado / trabalho necessário |
|---|---:|---|---|
| TEN-01 | P1 | Pendente | Completar inventário de FKs, pivots, polimórficas, onDelete e driver por tabela. Armazém/Core têm FKs compostas fortes; Atelier/Estúdio/Faturação inspeccionados dependem mais de FKs simples e validação de serviço. |
| TEN-02 | P1 | Pendente | Testes negativos cross-tenant para Pedido→Cliente/Medida/Responsável/Fatura/Recibo; Sessão→Sala/Cliente/Projecto; Projecto→Cliente; Fatura→Série/Cliente/documento origem; pivots e anexos. |
| TEN-03 | P1 | Pendente | Adicionar constraints compostas selectivas depois de detectar dados legados e validar impacto, sem quebrar histórico fiscal. |
| TEN-04 | P1 | Pendente | Auditar todos os `withoutGlobalScopes()`, Query Builder, SQL raw, comandos e jobs; exigir empresa explícita e validar entidades secundárias. |
| TEN-05 | P1 | Pendente | Verificar igualdade de empresa em evidências NC/ND e AGT submissions polimórficas. Algumas relações têm FK simples e a coerência depende da aplicação. |
| TEN-06 | P1 | Pendente | Corrigir corrida em `UtilizadorController::alternarAtivo()`: revalidar hierarquia do alvo depois do lock/reload dentro da transacção. Corrida inferida estaticamente, não exploração demonstrada. |
| TEN-07 | P2 | Pendente | O middleware `IdentificarTenant` bloqueia a conta inactiva no pedido seguinte, faz logout e invalida a sessão corrente; Sanctum também é revogado. Falta teste multi-sessão e decisão sobre limpeza imediata de sessões antigas/remember token, sem confundir registos persistentes com acesso ainda autorizado. |
| TEN-08 | P1 | Pendente | Criar processo seguro de recuperação de tenant sem Administrador activo, com verificação de titularidade, aprovação independente, notificação e auditoria imutável. |
| TEN-09 | P1 | Pendente | Proteger superadmins: inventário, 2FA forte, revisão periódica, break-glass offline e testes de rotas de segurança sem empresa. |
| TEN-10 | P2 | Pendente | Testar protecção do último Administrador em despromoção e concorrência; cobertura dedicada não foi localizada. |
| TEN-11 | P2 | Pendente | Rever se convites/permissões delegadas devem expirar, ser suspensos após desactivação ou exigir reaprovação após promoção/reactivação. |
| TEN-12 | P2 | Pendente | Rever diferenças MySQL/SQLite nas FKs RESTRICT/CASCADE e triggers; algumas alterações fiscais RESTRICT só são aplicadas em MySQL. |
| TEN-13 | P2 | Pendente | Formalizar contrato de actor/capacidade para consumidores internos de FaturacaoGateway. Serviços validam tenant/invariantes, mas autorização por papel depende do caller. |
| TEN-14 | P2 | Pendente | Confirmar constraints de idempotência/concorrência no check-out de sessão Estúdio; `cobrarSessao()` depende de lock do controlador. |

### E. Fiscalidade, documentos e chaves

| ID | Prioridade | Estado | Achado / trabalho necessário |
|---|---:|---|---|
| DOC-01 | P1 | Confirmado como controlo existente; manter | Facturas/recibos/notas emitidos têm triggers de imutabilidade; linhas fiscais e séries têm protecções adicionais. Não remover nem contornar. |
| DOC-02 | P1 | Pendente | Confirmar paridade de imutabilidade em todos os drivers suportados e tabelas auxiliares; triggers observados em MySQL/SQLite, mas outras protecções FK podem diferir. |
| DOC-03 | P1 | Pendente | Criar testes negativos de Fatura→Série/Cliente, NC/ND→origem/cliente e Recibo→Factura/Cliente de outra empresa. |
| DOC-04 | P1 | Pendente | Inventariar chaves públicas históricas em falta. Não reconstruir chave histórica usando chave actual por suposição. |
| DOC-05 | P1 | Bloqueado por validação AGT | Confirmar formalmente titularidade, provisionamento, comunicação, versão e revogação das chaves documentais (questão H10). |
| DOC-06 | P2 | Pendente | `VerificarCadeiaFiscalCommand` usa chave actualmente instalada/override para documentos antigos; resolver chave pública por `chave_versao` para evitar falso inválido após rotação. |
| DOC-07 | P2 | Pendente | Aplicar verificação de permissões de ficheiro à chave privada do software, como às chaves empresariais. |
| DOC-08 | P2 | Pendente | Definir KMS/HSM ou plano de protecção, rotação e backup cifrado de chaves privadas; validar restauro. |
| DOC-09 | P2 | Pendente | Definir FK/retensão/backup do arquivo histórico `faturacao_chaves_publicas`. |
| DOC-10 | P2 | Pendente | Completar testes de retenção e integridade de AGT submissions, evidências e pivots em MySQL/SQLite. |
| DOC-11 | P2 | Pendente | Definir retenção e anonimização de clientes sem quebrar documentos emitidos e obrigações fiscais. |
| DOC-12 | P2 | Bloqueado por homologação | SAF-T Payments, FA, RC e regimes não homologados continuam bloqueados; não activar por conveniência. |

### F. Ficheiros, armazenamento, backups e recuperação

| ID | Prioridade | Estado | Achado / trabalho necessário |
|---|---:|---|---|
| OPS-01 | P1 | Pendente | Criar backup/restore automatizado, versionado, cifrado, off-site, com retenção, checksums, alertas e testes de restauro. Não foi encontrada prova de processo completo executável. |
| OPS-02 | P1 | Pendente | Definir RPO/RTO, responsáveis, frequência, retenção, protecção contra ransomware e exercícios de recuperação. |
| OPS-03 | P1 | Pendente | Testar restauro conjunto de BD, storage privado, chaves fiscais, APP_KEY, configuração e versão de código. |
| OPS-04 | P1 | Pendente | Criar reconciliação BD↔filesystem e registo durável de falhas/retries para remoção de ficheiros. Hoje BD e filesystem não são atómicos. |
| OPS-05 | P1 | Pendente | Inventariar fotos Atelier legadas potencialmente públicas; validar checksum/cópia privada antes de apagar origem. Migration histórica pode continuar após falhas. |
| OPS-06 | P1 | Pendente | Definir storage partilhado/S3 testado para múltiplas instâncias; Atelier usa local apesar de S3 estar configurado. |
| OPS-07 | P1 | Pendente | Proteger exportação CLI de dados pessoais Atelier: stdout contém contactos, mensagens e tentativas; definir operador, motivo, destino privado cifrado, permissões, retenção e eliminação verificável. |
| OPS-08 | P1 | Pendente | Proteger APP_KEY como ponto de recuperação de dados cifrados; inventariar dados dependentes e testar APP_PREVIOUS_KEYS/rotação/rollback. Não rodar por rotina. |
| OPS-09 | P2 | Pendente | Definir secret manager/Vault/KMS e acesso de runtime; actualmente configuração usa env/ficheiros, sem integração encontrada. |
| OPS-10 | P2 | Pendente | Definir política de rotação/revogação de ProxyPay API/webhook secrets. |
| OPS-11 | P2 | Pendente | Definir retenção de SAF-T, evidências, masters/previews de áudio, fotos e ficheiros temporários. |
| OPS-12 | P2 | Pendente | Auditar falhas de cleanup após commit em Atelier, Estúdio e Faturação; criar reconciliação e relatório por tenant. |
| OPS-13 | P2 | Pendente | Definir retenção de logs, Activitylog, Outbox e evidência mínima após expurgo de dados pessoais. |

### G. Outbox, notificações, consentimento e privacidade

| ID | Prioridade | Estado | Achado / trabalho necessário |
|---|---:|---|---|
| MSG-01 | P1 | Pendente | Migrar notificações gerais Estúdio e caminhos legados Atelier para Outbox central, com empresa/cliente/finalidade/consentimento/idempotência por canal. |
| MSG-02 | P1 | Pendente | Corrigir risco de retry no job legado Estúdio: telefone pode ter sido aceite e e-mail falhar, repetindo telefone no retry. |
| MSG-03 | P1 | Pendente | Definir política de revalidação de consentimento/contacto/serviço no momento do envio e após suspensão. Preservar comunicações legalmente obrigatórias. |
| MSG-04 | P1 | Pendente | Persistir actor identificável, motivo e prova na resolução manual de notificações `unknown_result`; considerar dupla aprovação para requeue. |
| MSG-05 | P2 | Pendente | Definir retenção/expurgo Outbox sem apagar evidência mínima; dados cifrados dependem de APP_KEY. |
| MSG-06 | P2 | Pendente | Confirmar callbacks/IDs/consulta de estado de fornecedores; aceite pelo provider não significa entregue/lido. |
| MSG-07 | P2 | Pendente | Migrar envio de convites Core para Outbox: falha SMTP após commit deixa convite válido sem mensagem; reenvio substitui convite. |
| MSG-08 | P2 | Pendente | Testar revogação tardia de consentimento, módulo desactivado com job pendente, falha parcial de canal e callbacks duplicados. |
| MSG-09 | P2 | Pendente | Rever transferência internacional de dados WhatsApp/SMS e autorização dos fornecedores reais. |
| MSG-10 | P2 | Pendente | Rever eliminação de Outbox no comando de expurgo Atelier: distinguir payload pessoal de metadados mínimos de auditoria. |

### H. Registo, convites, autenticação e continuidade

| ID | Prioridade | Estado | Achado / trabalho necessário |
|---|---:|---|---|
| AUTH-01 | P1 | Pendente | Definir protecção anti-abuso de registo/trial além de throttle IP; decidir elegibilidade e limites de trial sem bloquear utilizadores legítimos. |
| AUTH-02 | P1 | Bloqueado por decisão | Decidir verificação obrigatória de e-mail do primeiro Administrador. Hoje `CORE_EXIGIR_EMAIL_VERIFICADO` é false por omissão; validar entrega/reenvio antes de activar. |
| AUTH-03 | P1 | Pendente | Migrar convites para Outbox e garantir entrega, reenvio idempotente e auditoria. |
| AUTH-04 | P1 | Pendente | Testar integração real do RegistoEmpresaService: bootstrap, papel, permissões, dependências, rollback e falhas de envio. O teste localizado mocka o serviço. |
| AUTH-05 | P1 | Pendente | Criar fluxo de recuperação de tenant sem Administrador, transferência de titularidade e substituição formal do Administrador principal. |
| AUTH-06 | P1 | Pendente | Rever 2FA obrigatório para Administradores/Gestores e protecção de superadmins; não foi localizada imposição por papel. |
| AUTH-07 | P2 | Pendente | Normalizar NIF consistentemente (trim/uppercase conforme regra oficial) e testar unicidade/case sensitivity em MySQL/SQLite. Não alterar formato sem confirmação AGT. |
| AUTH-08 | P2 | Pendente | Testar sessões web após reset de palavra-passe, desactivação de utilizador e reposição de 2FA. |
| AUTH-09 | P2 | Pendente | Rever diferenças temporais na recuperação de palavra-passe e enumeração de e-mail em registo/convites. |
| AUTH-10 | P2 | Pendente | Persistir versão/texto/tempo/actor da aceitação dos termos com evidência durável. |
| AUTH-11 | P2 | Pendente | Inventariar superadmins activos, eventos de criação/desactivação/recuperação e procedimento break-glass offline. |
| AUTH-12 | P2 | Pendente | Definir retenção dos eventos de autenticação/2FA sem guardar tokens, códigos ou segredos. |

### I. Quotas, relatórios e desempenho

| ID | Prioridade | Estado | Achado / trabalho necessário |
|---|---:|---|---|
| SCALE-01 | P1 | Pendente | Paginação/autocomplete server-side para formulários que carregam catálogos completos (clientes/produtos/utilizadores). |
| SCALE-02 | P1 | Pendente | Avaliar lock da linha Empresa no Armazém, que serializa movimentos de produtos diferentes dentro do tenant. Só alterar após testes concorrentes MySQL. |
| SCALE-03 | P2 | Pendente | Substituir `whereDate` por intervalos timestamp em consultas de movimentos/relatórios quando EXPLAIN confirmar ganho. |
| SCALE-04 | P2 | Pendente | Medir índices para consultas mensais por empresa/data de emissão; não adicionar índices sem EXPLAIN/volume. |
| SCALE-05 | P2 | Pendente | Avaliar pesquisa `LIKE '%term%'`; considerar FULLTEXT/prefixo/índice especializado após medir. |
| SCALE-06 | P2 | Pendente | Medir/cachear KPIs com chaves tenant-scoped e invalidação correcta. |
| SCALE-07 | P2 | Pendente | Benchmark DB queue/cache vs Redis; Redis já suportado, mas defaults usam DB. Não mudar sem testar locks, persistência e retry. |
| SCALE-08 | P2 | Pendente | Medir memória/tempo de SAF-T em memória e CSV; considerar geração assíncrona/chunking sem alterar ordem fiscal. |
| SCALE-09 | P2 | Pendente | Criar dataset realista e testes de carga 10k/100k entidades, medir p50/p95/p99, CPU, memória, locks, deadlocks e filas. |
| SCALE-10 | P2 | Pendente | Definir quotas acumuladas de storage e operações; existem limites por ficheiro mas não quota total por tenant. |
| SCALE-11 | P2 | Pendente | Separar “facturado” de dinheiro recebido: KPI actual soma facturas emitidas, não recebimentos nem receita gateway. |
| SCALE-12 | P2 | Pendente | Rever quotas de utilizadores/facturas e confirmar valores efectivamente persistidos, não apenas PlanosSeeder; convites pendentes reservam vagas. |

### J. Observabilidade, operação e staging

| ID | Prioridade | Estado | Achado / trabalho necessário |
|---|---:|---|---|
| OBS-01 | P1 | Pendente | Monitor externo independente para scheduler/worker; alertas no próprio scheduler não detectam scheduler parado. |
| OBS-02 | P1 | Pendente | Provar entrega de alertas a responsável humano e processo de escalonamento. |
| OBS-03 | P1 | Pendente | Criar staging HTTPS representativo com MySQL, filas, storage, e-mail e integrações de sandbox. Não existe actualmente. |
| OBS-04 | P1 | Pendente | Validar CSP em staging com relatórios, resolver violações e só depois considerar Enforce global. Módulos não validados permanecem Report-Only. |
| OBS-05 | P2 | Pendente | Health checks de DB, cache, storage, workers, ProxyPay e AGT; `/up` actual é básico. |
| OBS-06 | P2 | Pendente | Métricas de filas: profundidade, idade da mais antiga, retries, duração, throughput e falhas. |
| OBS-07 | P2 | Pendente | Alertar submissões AGT pendentes/rejeitadas envelhecidas e reconciliação de pagamentos. |
| OBS-08 | P2 | Pendente | Rever logging: stack default single/debug, retenção, redacção de dados pessoais e correlação. |
| OBS-09 | P2 | Pendente | Definir retenção de failed_jobs, Activitylog e evidência operacional. |
| OBS-10 | P2 | Pendente | Validar configurações efectivas de produção: APP_DEBUG, cookies Secure, SESSION_ENCRYPT, HTTPS, CORS/CSP, storage e segredos. |

---

## 4. Controlos positivos já identificados — preservar e provar

Estes pontos são bons fundamentos, mas continuam sujeitos a regressão e validação contínua:

1. **Faturação:** emissão de factura usa transacção/lock, valida estado, recalcula, numera e assina; reemissão do mesmo documento é idempotente.
2. **Concorrência de facturas:** existem testes MySQL com processos concorrentes para emissão simultânea e repetição da mesma factura; workflow CI prevê grupo `concorrencia-real`.
3. **Imutabilidade fiscal:** triggers bloqueiam alterações/eliminação de documentos emitidos e linhas; séries impedem retrocesso do contador e eliminação quando usadas.
4. **Abatimentos FA→FT:** validações de empresa, tipo, cliente, estado, saldo e idempotência; triggers protegem integridade e imutabilidade.
5. **Armazém:** FKs compostas fortes para empresa e relações internas em transferências, recepções, inventários, saldos e movimentos.
6. **Core permissões delegadas:** concessões tenant-scoped, limites por papel, actor/target sob lock e FKs compostas.
7. **Outbox:** chave idempotente por tenant/chave/canal, lease/lock, recipient/payload cifrados e estado indeterminado sem retry automático cego.
8. **Convites:** token aleatório, apenas hash persistido, uso único, expiração, papel/e-mail ligados ao convite e quotas reservadas.
9. **2FA:** TOTP de uso único sob lock, códigos de recuperação de uso único, segredo cifrado e revalidação do utilizador.
10. **SAF-T:** empresa derivada da sessão, filtros explícitos, pasta por tenant, validação de nome/metadata/XSD antes do download.
11. **Armazém relatórios:** filtros explícitos por empresa em saldos, armazéns, produtos e movimentos.
12. **Estúdio preview:** job transporta empresa e resolve a versão de áudio por empresa+ID.
13. **Ciclo de vida tenant:** eliminação lógica bloqueia acesso, revoga tokens e sessões; restauro não recupera tokens/sessões antigos.
14. **Soft delete:** clientes/produtos/fornecedores e algumas entidades Estúdio preservam referências históricas; armazéns são inactivados com bloqueios de operações pendentes.

Não remover estes controlos para simplificar implementações. Qualquer alteração deve adicionar testes de regressão.

---

## 5. Plano de execução recomendado

### Fase 0 — estabelecer linha de base e ambiente
- Confirmar branch/base e estado da PR antes de qualquer alteração.
- Garantir CI de documentação/dependências concluída.
- Criar staging HTTPS representativo e backups restauráveis.
- Inventariar dados legados inconsistentes antes de constraints ou limpeza.
- Registar matriz de risco e responsáveis.

### Fase 1 — fechar riscos P1 de isolamento e acesso
- MOD-02/03/07/08/09; TEN-01 a TEN-06; FISC-02/04; OPS-04/05/06/07.
- Começar por decisões de produto que bloqueiam o desenho.
- Testes negativos cross-tenant e de desactivação em rotas/downloads/jobs.
- Não tocar em documentos fiscais emitidos.

### Fase 2 — fechar ciclo financeiro e fiscal das subscrições
- FISC-01 a FISC-09; PAY-01 a PAY-07.
- Identidade fiscal da operadora e fronteira emissor/comprador.
- Contratos versionados, módulo livre e preço.
- Ligação idempotente pagamento→documento e reconciliação.
- Validar com contabilista/AGT e fornecedor antes de activar produção.

### Fase 3 — continuidade, segurança e privacidade
- AUTH-01 a AUTH-12; MSG-01 a MSG-10; TEN-07 a TEN-11.
- Recuperação de tenant, 2FA, convites Outbox, exportação de dados, consentimento e retenção.
- Evidência de actor e motivo para operações privilegiadas.

### Fase 4 — fiabilidade operacional e recuperação
- OPS-01 a OPS-13; OBS-01 a OBS-10.
- Backups, restauro, monitor externo, storage partilhado, reconciliação de ficheiros e alertas.
- Exercício de desastre com RPO/RTO medidos.

### Fase 5 — desempenho e capacidade
- SCALE-01 a SCALE-12.
- Profiling, EXPLAIN/ANALYZE, testes de carga e concorrência.
- Optimizar apenas com dados de medição e regressão.

### Fase 6 — validação final e encerramento
- Executar suite completa, MySQL concorrente, segurança, tenant A/B, staging e smoke tests.
- Rever issues/PRs, documentação, changelog e matriz.
- Só declarar pronto quando todos os P0/P1 estão resolvidos ou formalmente aceites, sem bloqueios fiscais/legais/operacionais ocultos.

---

## 6. Matriz mínima de evidência por tipo de correcção

| Área | Evidência obrigatória |
|---|---|
| Multi-tenancy | Teste tenant A/B, tentativa de ID cruzado, serviço e query directa/constraint quando aplicável. |
| FKs/migrations | Validação de dados existentes, migration fresh e upgrade, MySQL e SQLite, rollback quando seguro. |
| Fiscal | Imutabilidade, numeração, assinatura, snapshot, SAF-T/XSD, chave histórica e reconciliação. |
| Concorrência | Processos paralelos reais em MySQL descartável; não substituir por teste sequencial de colisão. |
| Pagamentos | Webhook válido/inválido/repetido, confirmação concorrente, reconciliação fornecedor e prova de liquidação. |
| Ficheiros | Upload/download autorizado, cross-tenant negado, checksum, falha de storage, retry e restauro. |
| Notificações | Idempotência por canal, falha parcial, unknown result, consentimento no envio e callbacks. |
| Autenticação | Sessões existentes, tokens, reset, 2FA, convite, utilizador desactivado e recuperação. |
| Performance | Dataset realista, EXPLAIN, p95/p99, memória, locks, filas e regressão. |
| Operação | Staging HTTPS, alertas entregues, backup restaurado e runbook executado. |

---

## 7. Registo de ambiente e limitações conhecidas

- Não existe ambiente de staging HTTPS confirmado.
- A auditoria descrita é predominantemente estática e baseada em leitura de código, migrations, rotas, serviços e localização de testes.
- Testes mencionados como existentes foram localizados; não assumir que foram executados nesta ronda.
- Não declarar ProxyPay real reconciliado/liquidado sem consulta independente ao fornecedor.
- Não declarar AGT homologado/certificado sem evidência oficial.
- Não declarar backup funcional sem restauro testado.
- Não declarar ausência de importadores, bypasses ou testes apenas por pesquisa textual sem resultados.
- A PR #284 é uma PR documental aberta e não deve ser confundida com integração em `main`.
- O estado de CI deve ser verificado no commit exacto que se pretende integrar.

---

## 8. Histórico desta âncora

| Data | Alteração |
|---|---|
| 30/12/2026 | Consolidação inicial dos achados das auditorias de arquitectura, Core, módulos, Faturação, Subscrições, pagamentos, segurança, multi-tenancy, dados, ficheiros, notificações, autenticação, desempenho, observabilidade, exportações e jobs. |

### Regra de actualização

Para cada alteração futura:
1. actualizar o estado do ID existente;
2. adicionar commit/PR/issue e ficheiros afectados;
3. registar a decisão e a evidência;
4. anotar testes executados e resultado exacto;
5. actualizar dependências e riscos residuais;
6. não apagar o histórico anterior.

---

## 9. Critério global de conclusão do projecto

A auditoria só pode ser encerrada quando:
- todos os P0 estão resolvidos;
- todos os P1 estão resolvidos ou formalmente aceites com mitigação, responsável e prazo;
- o catálogo modular e contrato comercial reflectem a decisão de módulos flexíveis;
- a operadora SaaS consegue facturar legalmente através do Faturação central, com isolamento e reconciliação;
- integridade multi-tenant é demonstrada em rotas, jobs, imports/exports, relações e base de dados;
- documentos fiscais e chaves históricas são preservados;
- pagamentos, reembolsos e reconciliação têm estados e provas coerentes;
- backups e restauros são testados;
- staging HTTPS e validação operacional existem;
- CI, testes MySQL concorrentes e testes de integração relevantes passam;
- documentação, issues, runbooks e decisões estão sincronizados com o código.

**Este documento é a âncora de trabalho, não um certificado de prontidão.** O projecto deve continuar a partir dos IDs e prioridades aqui definidos, sem reabrir auditorias já concluídas sem uma razão concreta ou evidência nova.


## 10. Nova auditoria — eliminação de dados, restauro e evidência operacional (30/12/2026)

### Evidência confirmada
- `CicloDeVidaEmpresaService` bloqueia a linha da empresa, é idempotente, faz soft delete e revoga tokens Sanctum e sessões web da tabela configurada quando o driver é database. Restauro apenas remove `deleted_at`; não reemite tokens/sessões antigos. Os testes `CicloDeVidaEmpresaTest` cobrem preservação de dados, idempotência, login/tenant bloqueados, isolamento entre empresas e login após restauro. Foram localizados, mas não executados nesta ronda.
- O controlador da plataforma chama `PlatformAuditLogger` em eliminação/restauro feitos pela interface. O logger exige superadministrador autenticado e grava o actor. Os comandos CLI `core:empresa-eliminar` e `core:empresa-restaurar` chamam directamente o serviço e não usam esse logger; o serviço apenas escreve Log warning com empresa_id, sem actor, motivo ou evidência de aprovação. Existe, portanto, diferença de auditabilidade entre UI e CLI.
- O restauro volta a permitir login dos utilizadores existentes e pode revalidar convites pendentes, segundo o fluxo documentado. Não foi encontrado checklist que verifique subscrição, pagamentos, módulos, pendências fiscais, jobs, storage e estado de contactos antes de reabrir a empresa.
- O comando Atelier `atelier:eliminar-dados-cliente` bloqueia cliente, impede apagar enquanto Outbox está em processamento, remove registos numa transacção e apaga ficheiros depois do commit. O comando ignora o booleano devolvido por `Storage::delete()`; os discos local/public têm `throw=false` e `report=false`. Uma falha de remoção pode, assim, não lançar excepção e o comando ainda imprimir sucesso. Não existe registo durável de ficheiro pendente nem reconciliador localizado.
- O comando aceita caminhos legados sob `atelier/pedidos/` além do prefixo privado por empresa. Bloqueia caminhos absolutos e traversal e preserva caminhos ainda referenciados, mas a regra legada é ampla; deve ser restringida por inventário/migração de ownership antes de limpeza automática.
- Existem testes para o caminho de sucesso, isolamento cross-tenant, Outbox em processamento, remoção de notificações e preservação de cliente/pedido. Corrige-se a nota anterior: há testes dedicados localizados em `CorrecoesAuditoria2Test` e `DadosNotificacaoClienteTest`; não foi localizada cobertura de falha real do filesystem, retorno false, retry/reconciliação, checksum pós-delete ou actor/auditoria CLI. Não foram executados nesta ronda.
- `atelier:exportar-dados-cliente` valida empresa+cliente e filtra as relações, mas escreve JSON completo em stdout com destinatário, payload, resposta/erros do fornecedor e histórico de tentativas. O uso em shell pode redireccionar para ficheiro sem controlo de destino, cifragem, retenção ou trilho de auditoria no comando. O risco é operacional/privacidade, não foi demonstrada exposição pública.

### Novos itens para a matriz
| ID | Prioridade | Estado | Trabalho necessário |
|---|---:|---|---|
| DATA-01 | P1 | Pendente | Fazer `Storage::delete()` verificar resultado/lançar erro e persistir remoções pendentes; não declarar sucesso enquanto existirem ficheiros por apagar. |
| DATA-02 | P1 | Pendente | Criar reconciliador BD↔filesystem com retries, checksum/ownership, relatório por empresa e alertas. |
| DATA-03 | P1 | Pendente | Restringir caminhos legados Atelier por inventário e ownership comprovado; nunca remover ficheiro órfão só porque tem prefixo legado genérico. |
| DATA-04 | P1 | Pendente | Criar auditoria actor/motivo para comandos CLI sensíveis (eliminação/restauro empresa, exportação/eliminação de dados); separar identidade de operador e execução automatizada. |
| DATA-05 | P1 | Pendente | Criar checklist e preflight de restauro de tenant: estado comercial/pagamentos, convites, utilizadores, módulos, jobs, ficheiros, fiscalidade e comunicação aos responsáveis. |
| DATA-06 | P1 | Pendente | Proteger exportação de dados pessoais Atelier: destino privado, permissões, cifragem, retenção, expurgo e auditoria; evitar payload sensível em stdout por omissão. |
| DATA-07 | P2 | Pendente | Testar falha/retorno false de storage, retry, idempotência, ficheiro partilhado, legado, checksum e reconciliação. |
| DATA-08 | P2 | Pendente | Testar diferença de comportamento entre sessão database e outros drivers de sessão no bloqueio de tenant eliminado. |
| DATA-09 | P2 | Pendente | Definir se convites pendentes voltam a valer após restauro; exigir revalidação/expiração e notificação quando apropriado. |

**Limite:** esta é revisão estática. Nenhum comando de eliminação/restauro/exportação foi executado contra dados reais; nenhum teste foi executado nesta etapa. Não houve alteração funcional.


## 11. Auditoria — backup, restauro e recuperação de desastre (30/12/2026)

### O que a documentação já exige
- `docs/deploy-producao.md` exige backup consistente antes de migrations, backup de base de dados + ficheiros privados + ficheiros legados necessários, cifragem, cópia separada do ambiente de produção e teste de restauração completa, incluindo acesso a ficheiros.
- O mesmo guia exige APP_KEY forte, persistente, protegida e com backup; não gerar por deploy. Valores cifrados dependem desta chave. Rotação não deve ser rotina e exige plano, backup, APP_PREVIOUS_KEYS e validação.
- `docs/operacao-core-07.md` descreve um procedimento específico para fotos Atelier: backup BD/discos privado e legado; inventário prévio de IDs/empresa/caminhos/disco/checksum; validar namespaces e ausência de caminhos partilhados; migrar; verificar checksum de destino; limpeza apenas após simulação, aprovação e backup restaurável.
- O guia operacional reconhece que `PedidoFoto` fixa disco local; configurar S3 genericamente não migra fotografias. Multi-instância exige volume privado partilhado ou alteração explícita testada.
- O mesmo guia exige classificar jobs/Outbox antes de iniciar workers e não executar scheduler/recuperação como teste inicial em dados reais.
- CI executa testes/migrations em ambientes descartáveis e workflow de E2E; isso não é backup, restauro nem prova de infraestrutura de produção.

### O que não foi comprovado
- Não foi localizada, na pesquisa estática dos workflows e scripts consultados, automação versionada de backup completo da BD e storage, política de retenção/rotação, cópia off-site, cifragem executada, checksum/manifesto, alerta de falha ou procedimento de restauro executável.
- Não existe evidência de backup real criado, nem de exercício de restauro concluído com medição de RPO/RTO.
- Não foi demonstrada consistência temporal entre snapshot da BD, storage privado/legado, ficheiros de chaves fiscais e configuração/segredos. Fazer cópias em momentos diferentes pode produzir referências a ficheiros ausentes ou ficheiros sem referência.
- Não foi demonstrado teste de recuperação de APP_KEY e dados cifrados (Outbox, TOTP e outros casts), nem recuperação coordenada de APP_PREVIOUS_KEYS.
- Não foi demonstrado backup/restauro das chaves privadas fiscais e da chave de software, nem correspondência pós-restauro entre chave privada, arquivo público histórico e documentos emitidos.
- A configuração S3 disponível não comprova que esteja activa, que os dados estejam migrados ou que exista versionamento/replicação/retention lock.
- O procedimento Atelier é documentação de execução; não há evidência de inventário ou checksum produzido no ambiente real.

### Novos itens
| ID | Prioridade | Estado | Trabalho necessário |
|---|---:|---|---|
| BAK-01 | P1 | Pendente | Inventariar todos os dados persistentes: BD, storage privado/legado, anexos, áudio, SAF-T, chaves privadas, arquivo público, APP_KEY, segredos, configurações, filas e logs necessários. |
| BAK-02 | P1 | Pendente | Implementar backup consistente e automatizado BD+ficheiros, com manifesto/versão temporal e estratégia para congelar ou coordenar escritas. |
| BAK-03 | P1 | Pendente | Cifrar backups em repouso e em trânsito, separar credenciais/chaves do ambiente de produção e restringir acesso. |
| BAK-04 | P1 | Pendente | Definir cópia off-site, imutabilidade/anti-ransomware, retenção, rotação e eliminação verificável. |
| BAK-05 | P1 | Pendente | Implementar verificação automática de integridade/checksum, alerta externo de falha e prova de sucesso por execução. |
| BAK-06 | P1 | Pendente | Criar runbook de restauro isolado: ordem de BD, storage, chaves, APP_KEY, configuração, workers e scheduler; validar versão e consistência cruzada. |
| BAK-07 | P1 | Pendente | Executar e registar teste de restauro integral, incluindo abrir ficheiros, descriptografar dados, validar assinatura fiscal histórica e login/tenant; medir RPO/RTO. |
| BAK-08 | P1 | Pendente | Testar recuperação APP_KEY/APP_PREVIOUS_KEYS e dados cifrados antes de qualquer rotação; guardar cópias de chave separadas e protegidas. |
| BAK-09 | P1 | Pendente | Testar backup/restauro de chaves fiscais privadas, chave software e arquivo público histórico; não misturar chaves de tenants nem da operadora. |
| BAK-10 | P2 | Pendente | Definir política de backup/restauro de filas, Outbox, jobs pendentes e eventos ProxyPay/AGT; evitar reenvio externo duplicado após recuperação. |
| BAK-11 | P2 | Pendente | Definir estratégia de snapshot/versão de storage S3 ou volume privado partilhado; validar multi-instância e recuperação de ficheiros Atelier/Estúdio/Faturação. |
| BAK-12 | P2 | Pendente | Fazer exercícios periódicos de desastre, com relatório, responsáveis, falhas encontradas e correcções. |

### Conclusão
A documentação de deployment e CORE-07 já estabelece bons requisitos e um procedimento cuidadoso para fotos Atelier. A lacuna é de prova operacional: não há evidência de automação/backup real, cópia off-site, monitorização, restauro completo ou exercício medido. Não afirmar que o projecto tem backups funcionais até executar um restauro independente. Nenhum backup/restauro foi executado nesta auditoria; nenhuma alteração funcional foi feita.


## 12. Auditoria — migrations, upgrade e rollback (30/12/2026)

### Evidência encontrada
- Existem migrations por módulo (Core, Faturação, Armazém, Atelier, Estúdio e Subscrições), com instalação base e evoluções incrementais.
- `scripts/verificar-migracoes.sh` foi criado para MySQL e descreve instalação limpa, validação de triggers/FKs, rollback das migrations novas, reaplicação, upgrade a partir da `main` e, opcionalmente, upgrade com dump de dados.
- O workflow `.github/workflows/ci.yml` executa suites em SQLite e MySQL 8.4 e concorrência real em MySQL. **Não chama** `scripts/verificar-migracoes.sh`; portanto, CI não prova o caminho upgrade da main, rollback e upgrade com dump.
- `docs/homologacao-agt.md` identifica H8 como instalação/upgrade/rollback MySQL pendente; não assumir que a suite MySQL equivale a esses cenários.
- Migrations de integridade Armazém/Faturação validam relações existentes e interrompem a execução quando encontram dados cruzados/divergentes. Isto é uma salvaguarda adequada: corrigir dados com relatório/auditoria, não contornar a validação.
- A migração de ledger `2026_11_16_000001_unificar_saldo_legado_com_armazens` verifica conflitos antes de escrever e deixa `down()` sem reversão destrutiva. Contudo, carrega todos os saldos legados, recolhe saldos por empresa/produto em consultas repetidas e mantém arrays de seeds/conflitos/agregados em memória; não é paginada e pode ter custo N+1/alto consumo em tenants grandes.
- A migração Atelier `2026_10_14_000002_atelier_mover_fotos_para_disco_privado` faz `writeStream`, verifica apenas se o destino existe e depois apaga a origem pública. Não verifica o retorno da escrita nem compara checksum antes de apagar. Um destino parcial que exista pode ser aceite; não há prova de que isso tenha causado perda, mas é risco de integridade em instalações novas.
- Migrations posteriores de fotos (`2026_12_01_000001`) são mais seguras: preservam origem, validam SHA-256 e só alteram o caminho após validar a cópia. A limpeza é separada e manual.
- Várias migrations têm `down()` intencionalmente vazio ou preservam FKs RESTRICT no rollback. Rollback não é estratégia universal; para alterações de dados irreversíveis deve existir procedimento forward-fix/restauro.
- `scripts/verificar-migracoes.sh` começa por `php artisan migrate:fresh --force` na base indicada pelo `.env`. A mensagem avisa que deve ser descartável, mas o script não valida nome/ambiente nem exige uma confirmação adicional. **Executá-lo contra a base errada pode apagar todos os dados.** Não foi executado nesta auditoria.

### Novos itens
| ID | Prioridade | Estado | Trabalho necessário |
|---|---:|---|---|
| MIG-01 | P1 | Pendente | `scripts/verificar-migracoes.sh` usa directamente a BD do `.env` e executa `migrate:fresh --force` sem confirmação/validação de APP_ENV, nome ou host; o passo opcional também executa `db:wipe --force`. Tornar fail-closed com confirmação explícita, bloqueio production e allowlist de BD descartável. |
| MIG-02 | P1 | Pendente | Criar job MySQL dedicado que execute o script numa BD de serviço descartável, ou equivalente isolado; não ligar o script à BD de produção nem usar credenciais reais. |
| MIG-03 | P1 | Pendente | Optimizar backfill do ledger Armazém: paginação/chunk, agregações SQL/índices e memória limitada; testar volume elevado, retomada e falha a meio. |
| MIG-04 | P1 | Pendente | Migração Atelier 2026-10-14 ignora retorno de `writeStream()` e apaga origem se apenas `exists(destino)` for verdadeiro; não verifica tamanho/hash. Uma escrita parcial pode deixar destino incompleto e eliminar origem. Não foi encontrado teste específico da migração. |
| MIG-05 | P1 | Pendente | Documentar para cada migration não reversível a estratégia forward-fix/restauro e ponto seguro de paragem; não depender de `migrate:rollback` para dados irreversíveis. |
| MIG-06 | P1 | Pendente | Definir cutover de upgrade: manutenção, bloquear escritas, parar/suspender workers e scheduler que alteram tabelas/ficheiros, backup, migrate, validação e reactivação controlada. |
| MIG-07 | P1 | Pendente | Exercitar upgrade da main para branch em MySQL com dump anonimizado representativo; confirmar contagens, totais, FKs, triggers, checksums e documentos históricos. |
| MIG-08 | P2 | Pendente | Acrescentar testes de migrations novas e rollback/reaplicação em MySQL/SQLite quando suportado, incluindo gatilhos recriados após ALTER TABLE. |
| MIG-09 | P2 | Pendente | Fazer inventário de migrations que silenciosamente ignoram drivers não suportados; falhar explicitamente em drivers não homologados em vez de marcar migração como aplicada sem constraint. |
| MIG-10 | P2 | Pendente | Definir política de schema changes de tabelas grandes (índices online, lock time, timeout, janela, compatibilidade expand/contract e deploy de código em duas fases). |
| MIG-11 | P2 | Pendente | Rever o script de validação: contar migrations novas versus alteradas, verificar todas as constraints/triggers críticas e garantir que upgrade com dump anonimizado não altera dados históricos. |

### Conclusão
Há boas salvaguardas de integridade e um script especializado de verificação MySQL, mas esse script não corre no CI e tem risco destrutivo se apontado para a base errada. O backfill de stock não está dimensionado para grandes volumes e a primeira migração de fotos não confirma checksum antes de apagar a origem. Não foi executado qualquer script, migration, rollback, dump ou alteração de dados nesta auditoria. Nenhuma alteração funcional foi feita.


## 13. Auditoria — integridade referencial entre módulos e tenants (30/12/2026)

### Protecções positivas verificadas
- Armazém: migrations 2026-11-17, 2026-11-18 e 2026-11-19 adicionam FKs compostas com `empresa_id` para transferências, armazéns origem/destino, produtos, linhas, receções, inventários, saldos e movimentos. Também validam dados existentes antes de aplicar constraints e bloqueiam a migration se encontrarem vínculos cruzados.
- Armazém: receção parcial inclui `transferencia_id` na linha de receção e FK composta que obriga a receção e linha referenciada a pertencerem à mesma transferência e empresa.
- Estúdio: migration 2026-11-17 adiciona triggers INSERT/UPDATE na pivot `projeto_musical_fatura`, validando que projeto e fatura pertencem à mesma empresa em SQLite e MySQL. A service `FaturacaoEstudioService::registrarRecibo` valida que a fatura pertence ao projeto e empresa antes de emitir e associar recibo.
- Faturação: `CompraService::criarRascunho` procura fornecedor e produtos por `empresa_id`, activos e válidos; `receber` recarrega compra por empresa, bloqueia e volta a validar produtos; pagamento volta a carregar compra por empresa e usa chave idempotente única por empresa. `FaturaService` valida cliente contra empresa e `ValidacaoLinhas` valida linhas/produtos com empresa.
- Atelier: FormRequests e serviços inspeccionados validam cliente/produto/responsável dentro da empresa em fluxos de criação; a relação de pedidos e documentos é tenant-scoped na aplicação.

### Lacunas de defesa em profundidade
- Compras: migration 2026-11-13 cria FKs independentes em `compras` (empresa/fornecedor), `compra_linhas` (empresa/compra/produto) e `compra_pagamentos` (empresa/compra). Não cria FKs compostas que garantam empresa igual entre pai e referência. Os serviços validados impedem os fluxos normais inspeccionados, mas escrita directa/novo caller pode criar linha ou pagamento cruzado.
- Atelier: `atelier_pedidos` tem FK independente para `empresa_id` e `cliente_id`; `medida_id`, `responsavel_id`, `fatura_id` e recibos também são FKs individuais. Não há constraint composta visível que obrigue cada referência ao mesmo tenant. `atelier_pedido_materiais` liga só por `pedido_id`; herda tenant via pedido, mas não contém `empresa_id`.
- Estúdio: `projetos_musicais` tem `empresa_id` e FK simples para cliente/utilizadores. `sessoes_estudio` tem `empresa_id` e FKs simples para sala, cliente, projeto e engenheiro. Os FormRequests/serviços validam no fluxo normal, mas a BD não força a igualdade de tenant para todas essas relações.
- Estúdio: pivot `projeto_musical_fatura` tem triggers de mesma empresa; pivot `projeto_musical_recibo` só tem FKs simples e unicidade do par, sem `empresa_id` nem trigger de correspondência projeto↔recibo. O serviço actual emite o recibo a partir de fatura do mesmo projeto, mas outro caller/escrita directa não tem esta defesa DB.
- Faturação: documento fiscal/cliente/serie/linhas continuam com várias FKs individuais; serviços validam tenant, mas a base não aplica uma constraint composta uniforme para cada associação. Evidência anterior: ausência de constraints compostas entre empresa do documento e cliente/série/documento de origem.
- As pesquisas de testes identificaram cobertura de isolamento geral, compra com fornecedor de outra empresa e constraints fortes de abatimentos/Armazém; não foi localizada cobertura negativa completa para todas as combinações acima. Não concluir ausência absoluta de testes sem pesquisa adicional.
- `CompraService` valida fornecedor e produto por empresa; teste `CompraFornecedorTest` inclui fornecedor de outra empresa recusado. Não é prova de que produto cruzado, linha/pagamento manipulados e todos os caminhos internos estejam cobertos.

### Novos itens
| ID | Prioridade | Estado | Trabalho necessário |
|---|---:|---|---|
| TEN-REL-01 | P1 | Pendente | Criar matriz completa de relações por módulo: pai, filho, tenant, referência, regra e protecção (serviço, request, FK composta/trigger). |
| TEN-REL-02 | P1 | Pendente | Acrescentar constraints compostas nas compras: compra↔fornecedor, linha↔compra/produto e pagamento↔compra, após validar e reconciliar dados existentes. |
| TEN-REL-03 | P1 | Pendente | Proteger Atelier pedidos: cliente, medida, responsável e documentos têm de pertencer à empresa do pedido; definir FKs/índices compostos ou triggers suportados. |
| TEN-REL-04 | P1 | Pendente | Proteger Estúdio projectos/sessões: cliente, sala, utilizadores e projecto têm de corresponder ao tenant; validar e só depois adicionar constraints. |
| TEN-REL-05 | P1 | Pendente | Proteger pivot `projeto_musical_recibo` com validação de empresa entre projeto e recibo, seguindo padrão de trigger/FK e incluindo SQLite/MySQL. |
| TEN-REL-06 | P1 | Pendente | Rever todas as relações Faturação (documentos, linhas, cliente, série, origem e recibos) e uniformizar defesa DB sem quebrar imutabilidade/histórico. |
| TEN-REL-07 | P2 | Pendente | Criar testes negativos por relação: duas empresas A/B, tentar associar cada entidade de B a pai de A por HTTP, serviço e escrita DB directa. |
| TEN-REL-08 | P2 | Pendente | Verificar índices compostos e compatibilidade real MySQL/SQLite; constraints devem ser verificadas após upgrade e instalação limpa. |
| TEN-REL-09 | P2 | Pendente | Definir política para integridade de actor/responsável: user_id tem de pertencer à empresa do registo, incluindo histórico e utilizadores desactivados. |

### Conclusão
Armazém apresenta a protecção de integridade referencial mais completa ao nível da BD. Faturação e serviços de negócio têm validações de tenant importantes, mas compras, Atelier e Estúdio ainda dependem em várias relações de validação aplicacional, sem constraint composta equivalente. Não foi demonstrada exploração nem corrupção em produção; são lacunas de defesa em profundidade e cobertura. Nenhum dado foi alterado e nenhum teste foi executado nesta etapa.


## 14. Auditoria — consistência financeira e reconciliação de saldos (30/12/2026)

### Compras a fornecedores
- `CompraService::criarRascunho` calcula subtotal, IVA e total em cêntimos com `Dinheiro`; grava snapshots de descrição/preço/taxa por linha. Não movimenta stock enquanto rascunho.
- `receber` bloqueia compra, exige estado rascunho, recarrega produtos da mesma empresa, cria entradas de stock com chave determinística `compra:{id}:linha:{id}` e marca compra recebida na mesma transacção. Repetição da recepção é bloqueada pelo estado; teste cobre não duplicar stock.
- `registarPagamento` bloqueia compra, exige recebida, calcula saldo em cêntimos, rejeita zero/excesso, grava pagamento e actualiza `total_pago`/estado_pagamento na mesma transacção. Chave idempotente única por empresa; mesmo payload devolve existente, payload diferente é recusado. Testes cobrem parcial, total, repetição e excesso.
- Cancelamento só aceita rascunho sem pagamentos; compra recebida não tem fluxo de devolução/estorno/cancelamento inspeccionado. Não foi demonstrada integração de pagamento de fornecedor com banco/gateway nem comprovativo de liquidação externa; registo é interno.
- Lacuna FIN-12: `compras/criar.blade.php` não envia chave/intenção persistente; `CompraController::guardar()` chama `criarRascunho()` sem idempotência e o serviço sempre cria nova compra. Uma resposta perdida seguida de reenvio pode criar uma segunda compra; como a recepção credita stock por compra/linha, ambas podem ser recebidas e duplicar quantidades. Issue #303; achado estático, sem incidente demonstrado.
- Lacuna FIN-13: `compras/mostrar.blade.php` gera uma UUID nova ao renderizar o formulário de pagamento. O serviço `registarPagamento` protege retries apenas com a mesma chave; após resposta perdida e reload, a nova chave permite registar novamente o mesmo pagamento e inflacionar `total_pago`. A correcção exige intenção persistente e conclusão atómica com pagamento/total. Issue #304; achado estático, sem incidente demonstrado.
- Risco de consistência: `compras.total`, `total_pago` e `estado_pagamento` são valores materializados; pagamentos são linhas separadas. Não foi localizado comando/rotina de reconciliação que recalcule total das linhas, soma dos pagamentos e estado e reporte divergências. Escrita directa/erro histórico pode deixar valores divergentes sem detecção automática. Issue #305 (FIN-14) formaliza diagnóstico read-only, com cálculo em cêntimos e relatório, sem auto-reparação.
- A compra é módulo de compras/stock, não uma factura fiscal de fornecedor no motor de documentos emitidos. Não foi localizada ligação fiscal SAF-T/AGT para estas compras; não assumir que os pagamentos internos são recibos fiscais ou pagamentos bancários confirmados.

### Faturação — facturas, recibos, notas e adiantamentos
- `ReciboService::resumoDaFatura` relê a factura dentro da empresa e calcula recebido (recibos emitidos), creditado/debitado (notas emitidas) e abatido (adiantamentos) em cêntimos. Saldo = total factura + notas de débito − recibos − notas de crédito − abatimentos.
- Emissão de recibo valida factura/cliente/empresa, bloqueia factura e não permite ultrapassar saldo; teste `EmissaoSegurancaTest` cobre pagamentos parciais e excesso. NC/ND usam locks e validam origem/cliente; abatimentos bloqueiam FA/FT por ordem de ID, mesmo cliente, valores disponíveis e idempotência.
- `FluxoFiscalIntegradoTest` cobre ciclo FA recebida → abatimento → FT paga → NC parcial e verifica saldo final e pré-validação SAF-T. O próprio teste documenta que FA não pertence ao enum InvoiceType e o serializador SAF-T de Payments permanece bloqueado; não é prova de exportação fiscal completa.
- Lacuna: não foi localizada rotina geral de reconciliação para verificar reciprocidade de todas as relações documento↔recibo↔nota↔abatimento, duplicados sem chave, recibos órfãos, soma de recibos vs saldo, ou consistência de série/hash após importação/restauro. As consultas de saldo são dinâmicas e reduzem risco de cache desactualizada, mas não substituem relatório de anomalias.
- Recibos não têm chave de idempotência de negócio no contrato público `FaturacaoGateway::emitirRecibo`; locks e saldo evitam sobrepagamento, mas repetição após timeout pode criar um segundo recibo se ainda houver saldo. Gap já identificado anteriormente; exige chave por operação de recebimento e teste de retry.
- Notas de crédito/débito e recibos emitidos são imutáveis; correcção não deve editar totais históricos. Qualquer divergência deve ser corrigida por documento/fluxo fiscal autorizado e auditável.

### Stock — saldos por armazém e compatibilidade legada
- `ArmazemStockService` usa `armazem_stock_movimentos` e `armazem_stock_saldos` como fonte operacional; dentro da transacção actualiza também `stock_saldos` como projecção agregada de compatibilidade. Entrada/saída/ajuste verificam tenant, produto, armazém, saldo não negativo e idempotência quando chave fornecida.
- `StockService` legado encaminha operações para o armazém principal, calcula antes/depois do agregado e cria `stock_movimentos` legado na mesma transacção. O ajuste legado é saldo físico final do armazém principal, não total agregado.
- Testes encontrados cobrem repetição idempotente, chave reutilizada com dados diferentes, agregação de saldos e integração de compra recebida; não foram executados nesta auditoria. `tests/Feature/ArmazemStockIntegridadeTest.php` não verifica reconstrução histórica, continuidade da cadeia nem divergência entre os dois livros.
- Lacuna: não foi localizada rotina/command que reconstrua `armazem_stock_saldos` a partir dos movimentos, compare `stock_saldos` com a soma dos saldos por armazém, nem compare os movimentos legados com os movimentos por armazém. As duas tabelas de saldos e os dois livros de movimentos podem divergir por dados antigos, importação, intervenção manual ou bug não transaccional.
- A idempotência do stock só existe quando caller fornece chave. Compra recebida usa chave determinística; operações manuais podem omitir chave, pelo que retry HTTP/cliente pode duplicar entrada/saída se a primeira resposta se perder. Definir idempotência obrigatória para operações sujeitas a retry.
- O serviço bloqueia a linha da Empresa para serializar operações de stock do tenant; protege integridade mas limita concorrência entre produtos. Alteração só após benchmark e teste MySQL real.

### Subscrições e gateway
- Pagamento de subscrição é registo operacional do gateway; não está automaticamente ligado a fatura/recibo do módulo central Faturação. A decisão do produto é emitir documento fiscal pelo operador SaaS através da Faturação central; arquitectura e relação idempotente continuam pendentes (ver secção específica de operador/plataforma).
- Webhook e reconciliação local têm inbox/idempotência e verificação de montante; não há consulta independente completa ao estado do fornecedor nem reconciliação de liquidação/estorno. Não confundir pagamento confirmado no SaaS com settlement bancário confirmado.
- Não foi localizado fluxo de reembolso/chargeback nem ligação a nota de crédito fiscal; cancelamento de referência ProxyPay não equivale a reembolso de valor liquidado.

### Novos itens
| ID | Prioridade | Estado | Trabalho necessário |
|---|---:|---|---|
| FIN-01 | P1 | Pendente | Criar comando de reconciliação de compras: soma linhas vs subtotal/IVA/total, soma pagamentos vs total_pago e estado, por empresa; apenas relatório inicialmente. |
| FIN-02 | P1 | Pendente — Issue #301 | Criar diagnóstico somente de leitura: reconstruir saldos por armazém a partir dos movimentos, validar continuidade saldo_anterior/saldo_posterior, comparar soma por armazém com stock_saldos e reconciliar os livros legado/por armazém; definir tratamento de saldos de abertura. Não reparar automaticamente. Issue #301. |
| FIN-03 | P1 | Pendente | Implementar idempotência obrigatória por intenção de recebimento no `ReciboService`, Gateway e formulário central; chave persistente, hash do payload, unicidade e retorno do recibo original após retry/timeout. Abrange Faturação e Estúdio; Atelier tem protecção local parcial. Issue #292. |
| FIN-04 | P1 | Pendente | Fechar modelo de facturação fiscal das compras a fornecedores: documento de origem, NIF, referência, anexos, estado de validação e eventual SAF-T; não confundir com fatura emitida pela empresa. |
| FIN-05 | P1 | Pendente | Integrar pagamentos de subscrição com Faturação central do operador SaaS, relação pagamento↔documento fiscal única e reconciliação de falhas. |
| FIN-06 | P1 | Pendente | Implementar poller ProxyPay v2 com `GET /payments` e `DELETE /payments/{id}` após processamento durável; correlacionar `reference_id`/`custom_fields.pagamento_id`, validar montante e persistir evento. A v2 consultada não documenta `GET /references`; não assumir endpoints da v1. Liquidação bancária, reembolso/estorno e documento fiscal continuam por reconciliar. |
| FIN-07 | P2 | Pendente — Issue #302 | Persistir intenção idempotente nos movimentos manuais; a UUID é gerada em cada GET e muda após reload, permitindo duplicação após resposta perdida. Integrar intenção e movimento na mesma transacção. Issue #302. |
| FIN-08 | P2 | Pendente | Criar relatório de integridade fiscal: recibos/NC/ND/abatimentos órfãos, associação ao cliente/fatura, saldos negativos e séries/cadeias. |
| FIN-09 | P2 | Pendente | Testar concorrência MySQL real em recibos, abatimentos, pagamentos de compra e check-out de sessão Estúdio. |
| FIN-10 | P2 | Pendente | Definir processo de devolução a fornecedor e estorno de pagamento após compra recebida, com movimento de stock inverso auditado. |
| FIN-11 | P2 | Pendente | Criar testes de falha entre gravação de movimentos/linhas e reconciliação pós-restauro/importação; não corrigir automaticamente antes de relatório e aprovação. |
| FIN-12 | P1 | Pendente — Issue #303 | Idempotência na criação de compras: o formulário e o endpoint não persistem intenção/chave; resposta perdida e reenvio podem criar duas compras e, após receção de ambas, duplicar stock. Issue #303. |
| FIN-13 | P1 | Pendente — Issue #304 | Idempotência dos pagamentos a fornecedores perde-se no reload: a view gera UUID nova em cada GET; resposta perdida seguida de repetição pode duplicar pagamento e inflacionar `total_pago`. Criar intenção persistente transaccional. Issue #304. |
| FIN-14 | P1 | Pendente — Issue #305 | Criar reconciliação read-only dos totais das linhas, pagamentos e estado financeiro das compras, com precisão decimal, relatório e zero alterações automáticas. Issue #305. |

### Conclusão
Há boa consistência transaccional nos fluxos inspeccionados: compras, pagamentos, movimentos de stock, recibos, notas e abatimentos usam locks/transacções e cálculos em cêntimos. Os principais riscos são falta de reconciliação periódica entre valores materializados e linhas/movimentos de origem, duplicação em retry de recibos/operações sem chave, ausência de devolução/estorno e SAF-T incompleto para FA/Payments. Não foi demonstrada divergência financeira real em produção. Nenhum teste, comando de reconciliação ou alteração de dados foi executado nesta etapa.


## 15. Auditoria — dashboards, relatórios, filtros e apresentação de dados (30/12/2026)

### Isolamento e origem dos dados
- `TenantScope` é fail-closed: sem tenant e sem bypass explícito acrescenta `1=0`; com tenant filtra por `empresa_id`. `BelongsToTenant` instala a scope e também protege criação/alteração/eliminação. Isto explica porque consultas Eloquent em painéis e listagens inspeccionadas não repetem sempre `where empresa_id`.
- `PainelController` só consulta KPIs quando existe Empresa associada; conta de plataforma sem empresa recebe valores indisponíveis e não agrega tenants. As queries Fatura/Pedido/Sessao usam models tenant-scoped.
- `FaturaController::consultarFaturas` é partilhado por web e API, usa Eloquent tenant-scoped, pagina 20, inclui cliente/submissão AGT, aplica pesquisa e estado e limita utilizadores sem permissão DOCUMENTOS_VER a rascunhos. `FaturaResumoResource` não expõe hash, snapshot fiscal, NIF, contactos nem observações.
- `SafTExportController` deriva empresa do utilizador autenticado, guarda/lista/descarrega em pasta por empresa, valida padrão de nome e metadata de estado validado/XSD. Período é validado antes do job.
- Relatório Armazém usa explicitamente `empresa_id` nos saldos, armazéns, produtos e movimentos. Em queries com `withoutGlobalScopes()` (produtos) repõe filtro explícito de empresa. Export CSV usa mesmos filtros de saldo e streaming, com neutralização de fórmula de folha de cálculo.

### Semântica dos indicadores
- Painel Core chama o KPI `Faturado este mês` e soma `valor_total` de facturas emitidas no mês por `data_emissao`. Não é dinheiro recebido nem receita líquida após notas de crédito. A nomenclatura actual evita chamar-lhe recebido, mas deve ser explicitada na documentação/tooltip.
- Painel Faturação separa documentos emitidos, total faturado e valor recebido em recibos no mês. São métricas brutas e independentes: total faturado não subtrai NC/ND; recebido conta recibos emitidos pela sua data de emissão, não necessariamente liquidação bancária reconciliada.
- Rascunhos são contados separadamente; não entram em faturado. Painel Core lista até cinco faturas recentes de qualquer estado (com estado indicado) e até cinco pedidos em curso.
- KPI Atelier conta pedidos cujo estado não é final; KPI Estúdio conta sessões agendadas/confirmadas/em curso com início nos próximos sete dias. Não são indicadores financeiros.
- Stock Faturação mostra total de produtos controlados, abaixo do mínimo e sem stock, usando saldo agregado `stockSaldo`. A comparação `saldo <= stock_minimo` trata zero como abaixo do mínimo quando stock_minimo é zero/nulo; por isso `stock_baixo` pode incluir `sem_stock` e os dois indicadores não são categorias disjuntas.
- Relatório Armazém compara saldo actual por armazém com mínimo configurado e mostra movimentos no intervalo escolhido. Exportação CSV exporta saldos filtrados, não movimentos.

### Lacunas / inconsistências de apresentação
- `ArmazemStockRelatorioController::index` calcula `totalAlertas` por empresa sem aplicar filtro `armazem_id` nem pesquisa; o cartão “Alertas de stock mínimo” permanece global mesmo quando a tabela está filtrada para um armazém/produto. Pode parecer divergência se o utilizador interpretar o cartão como subtotal dos resultados filtrados. Definir claramente global vs filtrado ou aplicar os filtros relevantes.
- `FaturaController::validarFiltrosConsulta` só aceita pesquisa e estado; não oferece intervalo de datas na listagem web/API. O painel mensal tem intervalo próprio. Se a listagem precisar de análise por período, falta filtro validado de data_inicio/data_fim e testes de limites inclusivos.
- Consultas de movimentos do Stock e Armazém usam `whereDate(created_at)`; pode reduzir utilização de índices normais. Gap de desempenho já registado em secção de performance; não é divergência funcional demonstrada.
- Painel Core permite que conta sem Empresa passe na condição de apresentação `!$empresa` para o botão “Nova fatura”; o controller fornece KPIs vazios e a rota está protegida por tenant, pelo que não é fuga de dados, mas é uma acção visualmente disponível que não tem contexto de emissor e pode falhar ao abrir. Corrigir a regra de apresentação para exigir Empresa/tenant.
- KPI de utilizadores usa a subscrição activa/pendente mais recente e o snapshot de limites; se não houver chave de limite, mostra apenas contagem e nota “Limite não definido”. Deve ser consistente com `LimitesPlanoService` e indicar quando limite vem de fallback do plano, não apenas do snapshot.
- Faturas/recibos recentes são ordenados por ID, não por data de emissão; rascunhos sem emissão e documentos criados/alterados em sequência diferente podem surgir como “recentes” sem corresponder à data fiscal. Definir se “recentes” significa criação ou emissão e ordenar/rotular de acordo.
- Não foram executados testes de interface, consultas SQL/EXPLAIN ou comparação de dados reais; não se conclui que existam valores incorrectos em produção.

### Novos itens
| ID | Prioridade | Estado | Trabalho necessário |
|---|---:|---|---|
| DASH-01 | P1 | Pendente | Corrigir botão “Nova fatura” no painel Core: só apresentar quando há Empresa/tenant e acesso efectivo ao serviço/rota. |
| DASH-02 | P1 | Pendente | Definir glossário de KPIs: faturado bruto, recebido em recibos, saldo em dívida, NC/ND, abatimentos e liquidação de gateway; não misturar conceitos. |
| DASH-03 | P1 | Pendente | Decidir se cartão de alertas Armazém é global ou filtrado; alinhar totalAlertas com filtros e indicar âmbito no título. |
| DASH-04 | P2 | Pendente | Adicionar filtros de período à listagem de facturas se requisito confirmado, com datas inclusivas e testes de timezone/limites. |
| DASH-05 | P2 | Pendente | Alinhar cálculo/nota do limite de utilizadores com LimitesPlanoService e snapshot/fallback real. |
| DASH-06 | P2 | Pendente | Definir semântica de “recentes” e ordenar por created_at ou data_emissao conforme rótulo, distinguindo rascunhos. |
| DASH-07 | P2 | Pendente | Rever KPIs stock_baixo/sem_stock para explicitar sobreposição ou tornar categorias disjuntas. |
| DASH-08 | P2 | Pendente | Substituir whereDate por intervalos timestamp quando EXPLAIN MySQL confirmar ganho, preservando limites de data e timezone. |
| DASH-09 | P2 | Pendente | Criar testes de contrato para dashboards/relatórios: tenant A vs B, permissões, filtros, estados, período, export CSV e agregados. |

### Conclusão
As queries principais inspeccionadas respeitam o isolamento de tenant por TenantScope ou filtro explícito; SAF-T e CSV usam pastas/queries por empresa. Os principais problemas encontrados são semântica e âmbito dos indicadores, cartão global de alertas que não acompanha filtros, botão de emissão apresentado a conta sem tenant e falta de alguns filtros/definições. Não foi demonstrada fuga entre tenants nem divergência de valores reais. Nenhum código funcional foi alterado e nenhum teste foi executado.


## 16. Auditoria — continuidade dos fluxos operacionais e recuperação de submissões (30/12/2026)

### Armazém — receção parcial de transferências
- A página de transferências gera um UUID novo por transferência em cada renderização GET e injeta-o no formulário como `chave_idempotencia`.
- O serviço persiste a chave e o payload da receção; repetição com a mesma chave/payload é idempotente e a mesma chave com payload diferente é rejeitada. Os testes existentes cobrem esses cenários.
- Porém, após uma submissão aceite cuja resposta se perde (timeout/rede), o utilizador recarrega a página e recebe outro UUID. Se voltar a submeter a mesma quantidade parcial, o backend interpreta como uma nova receção válida, desde que ainda caiba no saldo expedido, podendo creditar stock novamente. É uma janela concreta de duplicação por repetição manual após resposta perdida; não é prova de incidente ocorrido.
- A chave deve sobreviver à tentativa e à recarga: persistir tentativa/rascunho no servidor, gerar chave estável por formulário e manter o payload submetido até confirmação, ou expor recibo de operação consultável. A idempotência não deve depender de um UUID descartável por GET.
- A criação de transferência chama `ArmazemTransferenciaService::criar()` sem capturar `DomainException`/`InvalidArgumentException`; regras de negócio que falhem após validação HTTP (ex.: armazém desativado entre validação e lock) podem resultar em erro 500 em vez de mensagem recuperável. Os métodos expedir/receber/parcial/cancelar já tratam `DomainException`. Adicionar tratamento consistente e log seguro.

### Armazém — inventário
- Fluxo explícito: abrir inventário, registar contagem de cada produto, submeter; sem divergências conclui sem movimento; com divergência aguarda aprovação. Movimentos dos produtos ficam bloqueados enquanto aguarda aprovação.
- Aprovação/rejeição exige utilizador diferente de quem abriu, submeteu ou registou qualquer contagem, incluindo contagens anteriores reescritas; histórico de cada contagem é persistido. Aprovação gera movimentos auditáveis e rejeição regista motivo e liberta movimentos sem ajustar stock.
- Testes existentes cobrem isolamento entre empresas, autoaprovação, recontagem, bloqueio de movimentos, rejeição e inventário sem divergências. Não foram executados nesta auditoria.
- Não foi encontrada ação de reabrir inventário rejeitado; pode iniciar-se novo inventário após rejeição. Confirmar se é comportamento desejado e se a interface explica a necessidade de novo inventário.

### Atelier — estados e faturação
- Transições de pedido são explícitas e bloqueiam saltos inválidos. Entrega exige FT final emitida e saldo fiscal zero; cancelamento é bloqueado quando já existe FT emitida, exigindo regularização fiscal própria.
- Cancelamento com sinal recebido não executa devolução automática: o utilizador recebe aviso para regularizar devolução/retenção com contabilidade. Isto é um processo manual deliberado/documentado, mas falta workflow com estado, valor, aprovação e evidência para fechar a tarefa sem sair do sistema.
- O fluxo de sinal e pagamento final emite recibo através do gateway central; falhas conhecidas são apresentadas ao utilizador. Não foi provada cobertura de recuperação de falha de armazenamento de ficheiros durante criação inicial do pedido (as fotos são gravadas dentro da transação BD, mas filesystem não participa da transação).

### Estúdio — agenda e check-out
- Agendamento bloqueia a sala com lock, valida intervalo e conflito de sobreposição; salas diferentes podem agendar em paralelo.
- Check-in só em sessão agendada/confirmada e dentro da antecedência configurada; check-out só em curso. Cancelamento de sessão em curso é recusado para não apagar horas usadas.
- Check-out regista conclusão e tenta faturar numa transação separada. Se faturação falhar, a sessão continua concluída e a interface orienta o utilizador a usar «Faturar» depois; isto é uma recuperação explícita. A operação de faturação é serializada com lock da sessão.
- O serviço de agenda e controladores foram inspeccionados; não foram executados testes de ponta a ponta de agenda/choque concorrente/check-in/out neste ciclo.

### Novos itens
| ID | Prioridade | Estado | Trabalho necessário |
|---|---:|---|---|
| FLOW-01 | P1 | Pendente | Tornar a chave idempotente da receção parcial estável entre submissão, timeout e recarga; impedir crédito duplicado por retry manual. Issue #295. |
| FLOW-02 | P1 | Pendente | Teste HTTP que simula resposta perdida/reenvio da receção parcial, incluindo reload, comprovando um único crédito. |
| FLOW-03 | P2 | Pendente | Tratar DomainException/InvalidArgumentException na criação de transferência e devolver mensagem recuperável, com log técnico sem dados sensíveis. |
| FLOW-04 | P2 | Pendente | Confirmar UX/decisão para inventário rejeitado: abrir novo inventário, recontagem controlada ou reabrir com histórico. |
| FLOW-05 | P1 | Pendente | Criar workflow interno de devolução/retenção de sinal em pedidos Atelier cancelados, com valor, motivo, aprovação, estado e evidência contabilística/fiscal. |
| FLOW-06 | P2 | Pendente | Testes E2E dos fluxos completos: orçamento→fatura, pedido→sinal→fatura final→recibo→entrega, sessão→check-out→fatura, inventário→aprovação, transferência→receção parcial/final. |
| FLOW-07 | P2 | Pendente | Testar falhas de filesystem no pedido Atelier e garantir compensação/reconciliação durável dos ficheiros. |

### Conclusão
Os fluxos de inventário, agenda e pedido têm regras de estado e várias salvaguardas; o check-out do Estúdio possui caminho explícito para faturar depois de falha. O principal risco funcional novo é a chave de idempotência da receção parcial de transferência ser regenerada a cada GET, permitindo que um retry manual após resposta perdida seja tratado como nova operação. Também há tratamento de exceções incompleto na criação de transferência e regularização manual de sinais em pedidos cancelados. Nenhuma alteração funcional ou execução de testes foi realizada.

## UX — formulários, validação e recuperação de erros (30/12/2026)

Revisão estática de PedidoController, GuardarPedidoRequest, views de criação Atelier/Faturação/transferências Armazém e controladores de recibos/sessões:
- **Atelier — erro de validação invisível (UX-01, P1):** GuardarPedidoRequest valida campos e referências tenant-scoped; Laravel redirecciona com erros e input, mas pedidos/criar.blade.php não renderiza $errors nem @error. O utilizador pode voltar ao formulário sem saber que campo falhou. Os valores old() são parcialmente repostos, mas sem resumo nem associação visual do erro ao campo.
- **Armazém — perda de linhas dinâmicas após validação (UX-02, P1):** a view de transferências cria linhas adicionais por template JavaScript; após falha de validação, o HTML volta a renderizar apenas a linha inicial e não repõe old('linhas'). O alerta mostra só o primeiro erro, sem apontar a linha/campo. Produtos/quantidades adicionados dinamicamente podem desaparecer após submissão inválida.
- **Armazém — selecção antiga incompleta (UX-03, P2):** o select de origem usa old(), mas o select de destino e a primeira linha de produto não repõem explicitamente o valor antigo. A receção parcial também repõe inputs a zero após erro; deve preservar contexto sem tratar quantidades antigas como confirmação automática.
- **Faturação — padrão melhor:** formulário de fatura mostra resumo de erros e preserva linhas iniciais; recibos mostram todos os erros e preservam valor/meio de pagamento. É referência para harmonizar Atelier/Armazém.

### Novos itens
| ID | Prioridade | Estado | Trabalho necessário |
|---|---:|---|---|
| UX-01 | P1 | Pendente | Mostrar erros gerais e por campo no formulário de criação de pedido Atelier, com aria-describedby, foco/âncora e preservação dos dados válidos; adicionar testes HTTP/Blade. |
| UX-02 | P1 | Pendente | Reconstituir todas as linhas dinâmicas da transferência Armazém após validação, manter produto/quantidade e apresentar erros por linha; teste de submissão inválida. |
| UX-03 | P2 | Pendente | Repor todos os selects/valores antigos no formulário de transferência e receção parcial, sem reutilizar quantidades antigas como confirmação automática. |

### Limites
Auditoria estática da main e views encontradas via GitHub; não houve browser, JavaScript real, submissões HTTP, testes ou alterações funcionais. Não foi verificado o comportamento visual em telemóvel nem a acessibilidade com leitor de ecrã.
## UX — correspondência entre permissões e ações visíveis (30/12/2026)

Revisão cruzada das views com as rotas e matrizes de papéis identificou acções visíveis sem capacidade correspondente. As rotas mantêm middleware de autorização, portanto os casos abaixo são bloqueios de UX/fluxo (403 ao submeter), não bypass de segurança:
- **UX-04 — Atelier, agendamento de provas (P1):** `pedidos/mostrar.blade.php` apresenta sempre o formulário `atelier.provas.guardar`. A rota exige `atelier.provas.gerir`, mas `PapeisAtelier::PERMISSOES_COSTUREIRA` não inclui essa capacidade. Uma Costureira com acesso ao pedido pode preencher e submeter um formulário que será recusado pelo middleware.
- **UX-05 — Armazém, inventários (P1):** a view mostra contagem, concluir e cancelar apenas com base no estado `em_contagem`; não verifica `armazem.inventarios.contar`, `.concluir` e `.cancelar`. As rotas exigem cada permissão separadamente. Utilizadores com `inventarios.ver` sem as capacidades operacionais veem botões que resultam em 403.
- **UX-06 — Estúdio, lista de sessões (P1):** a rota GET da lista aceita qualquer uma das permissões do conjunto geral do Estúdio; o papel Engenheiro recebe `upload-audio` e `atualizar-estado-projeto`, logo pode abrir a lista. A view, porém, mostra check-in, check-out, cancelar e reagendar sem testar `gerir-sessoes`/`checkin-checkout`; esses POST/PUT/DELETE são protegidos e serão recusados ao Engenheiro.
- **Padrão positivo:** no inventário, aprovar/rejeitar já são condicionados por `$podeAprovarInventario`/`$podeRejeitarInventario`; Faturação também usa `@can` para várias acções. Harmonizar as restantes views com o mesmo princípio, mantendo sempre a autorização no servidor.

### Novos itens
| ID | Prioridade | Estado | Trabalho necessário |
|---|---:|---|---|
| UX-04 | P1 | Resolvido (PR #286) | Formulário de agendamento de provas condicionado por `atelier.provas.gerir`; autorização de servidor preservada. |
| UX-05 | P1 | Resolvido (PR #285) | Inventários e transferências apresentam acções conforme permissões específicas; servidor mantém middleware de autorização. |
| UX-06 | P1 | Resolvido (PR #287) | Acções de agendamento, gestão, check-in/out e faturação condicionadas às permissões correspondentes. |

### Estado após integração das correções (30/12/2026)

- **PR #285 — Armazém** (merge squash `a5dd3f22f1d7664e26bdb2034d797f151498f45a`): adiciona `servico:faturacao` às rotas web do Armazém, mantém as protecções de tenant/subscrição/permissões e condiciona as acções de inventários e transferências às permissões correspondentes. Acrescenta teste negativo para empresa sem Faturação.
- **PR #286 — Atelier / UX-04** (merge squash `d24645dd5a67a19d1229543cb46a5714a0fb759a`): oculta o formulário «Agendar prova» quando falta `atelier.provas.gerir`; a rota e o FormRequest mantêm a autorização. Não foi acrescentado teste específico de renderização para este caso.
- **PR #287 — Estúdio / UX-06** (merge squash `4ee02f53760faf8a2f047e4bf60eb7be8f022d13`): condiciona as acções da lista de sessões às permissões de gestão e check-in/check-out; as rotas do servidor mantêm as protecções. Não foi acrescentado teste específico de renderização para este caso.
- **PR #281 — CSP com nonce por resposta** (merge commit `6e65326a3cc4e71678517552e2bd03aee034c88e`): integrada com CI e auditoria de dependências aprovados; `composer.lock` contém `egulias/email-validator` 4.0.7. A integração não conclui a validação operacional: staging HTTPS ainda não existe, pelo que OBS-03/OBS-04 permanecem pendentes e os módulos fora do Core continuam em Report-Only.
- As três PRs foram integradas na `main`. CI (qualidade, testes MySQL e E2E CSP) e auditoria de dependências terminaram com sucesso em cada PR.
- Não reabrir UX-04/05/06 sem regressão ou evidência nova. A cobertura dedicada de renderização continua a ser uma melhoria de testes, não um bloqueio de integração.

### Limites
Conclusões baseadas em leitura estática das views, rotas e matrizes de papéis da main. Não foram feitas submissões HTTP, testes, execução no browser ou alterações funcionais.

## Auditoria — recuperação de erros e continuidade após falha

### Evidência positiva
- **Estúdio — conflito de agenda e estado inválido:** `SessaoEstudioController` captura `ConflitoAgendamentoException` e `InvalidArgumentException` em criação/reagendamento/check-in/check-out/cancelamento e devolve mensagem ao utilizador. `AgendamentoService` valida duração, ordem do intervalo, sala activa e sobreposição dentro de transacção com lock da sala. Não foi identificada falha de recuperação neste caminho estático.
- **Estúdio — falha de faturação no check-out:** o check-out é persistido numa transacção separada da emissão. Se a emissão falhar por regra comercial/fiscal, a sessão permanece concluída e o controlador informa que a factura não foi emitida e pode ser tentada depois através de «Faturar». `FaturacaoEstudioService::cobrarSessao()` foi concebido para repetir sem duplicar a factura. É um padrão positivo de continuidade, embora não tenha sido executado teste E2E nesta auditoria.
- **Faturação — faturas e recibos:** os controladores capturam excepções de domínio/validação, falhas de assinatura e falhas inesperadas; devolvem mensagens seguras e preservam `withInput()` nos formulários de recibo. A emissão de recibo valida saldo dentro do serviço com lock da factura, evitando sobrepagamento concorrente. Não foi encontrada uma necessidade de alterar estes fluxos com base nesta leitura.

### Lacuna confirmada
- **FLOW-03 — Armazém, criação de transferência (P2):** `ArmazemTransferenciaService::criar()` volta a validar sob lock os armazéns e produtos e pode lançar `DomainException`/`InvalidArgumentException` se um armazém/produto for desactivado ou mudar de estado entre a validação HTTP e a transacção. `ArmazemTransferenciaController::store()` não captura estas excepções, ao contrário de `expedir()`, `receber()`, `rececaoParcial()` e `cancelar()`. A condição concorrente pode resultar em resposta 500 em vez de mensagem recuperável. A validação de `linhas` vazias/duplicadas no serviço também pode lançar `ValidationException`, que deve manter o tratamento padrão de validação.
- **Acção necessária:** capturar apenas as excepções de domínio esperadas no `store()`, devolver `back()->withInput()->with('erro', ...)` ou erros de validação estruturados, sem ocultar excepções inesperadas; acrescentar teste HTTP para armazém/produto desactivado entre validação e execução, e confirmar que nenhuma transferência parcial fica gravada.

### Limites
Revisão estática dos controladores/serviços em `main`. Não foram simuladas corridas, submetidos formulários, executados testes, nem alterado código funcional. As conclusões positivas não substituem teste concorrente real em MySQL.


## PAY-04 — recuperação de pagamentos via fila oficial ProxyPay v2 (30/12/2026)

### Evidência na documentação do fornecedor
Fonte oficial consultada: https://developer.proxypay.co.ao/v2/

- A API v2 documenta `GET /payments`, que devolve até 100 eventos de pagamento ainda não reconhecidos pelo cliente. A fila é persistente.
- Depois de processar o evento, a aplicação deve chamar `DELETE /payments/{id}` para o reconhecer e removê-lo da fila.
- O webhook é apresentado como alternativa à consulta periódica. A ProxyPay avisa que o mesmo pagamento pode ser enviado mais de uma vez em situações como timeout.
- `PUT /references/{id}` aceita `custom_fields`, e a documentação afirma que estes campos são copiados para o evento de pagamento.
- A documentação v2 consultada lista criação/actualização e eliminação de referências, mas não lista operação `GET /references`. A documentação v1 tem endpoints de consulta de referências; não os tratar como parte do contrato v2 sem confirmação explícita do fornecedor.

### Evidência no código actual
- `ProxyPayGateway` implementa `POST /reference_ids`, `PUT /references/{id}`, `DELETE /references/{id}` e processamento de webhook.
- A criação da referência já inclui `custom_fields.pagamento_id` e `custom_fields.empresa_id`, o que permite correlacionar um evento recuperado com o pagamento local.
- `GatewayPagamentoInterface` não define consulta da fila de pagamentos nem reconhecimento de evento.
- `ReconciliarPagamentosCommand` reprocessa a inbox local, repete cancelamentos e lista anomalias; não consulta `GET /payments` nem chama `DELETE /payments/{id}`.
- A inbox local deduplica pelo hash do corpo bruto. Para a fila v2, o identificador numérico `id` do evento do fornecedor deve ser persistido com unicidade por gateway, para evitar depender apenas da serialização JSON.

### Trabalho necessário
1. Acrescentar ao contrato do gateway operações explícitas para listar eventos de pagamento e reconhecer um evento processado.
2. Criar poller agendado e seguro contra concorrência, com paginação/tamanho máximo suportado e limites de tentativas.
3. Persistir cada evento remoto antes de o reconhecer, com `gateway`, ID remoto único, referência, montante, data, payload e estado de processamento.
4. Correlacionar por `reference_id` e `custom_fields.pagamento_id`; validar empresa, referência e valor com `PagamentoService`.
5. Reutilizar o mesmo caminho de confirmação dos webhooks. Um evento repetido deve ser inofensivo; reconhecer apenas depois de confirmado ou colocado numa fila de revisão durável, conforme política definida.
6. Não reconhecer silenciosamente eventos desconhecidos, com valor divergente ou sem referência local; mantê-los disponíveis para revisão e alertar.
7. Manter a reconciliação de liquidação bancária, taxas, reembolsos/estornos e documento fiscal como fluxos distintos. A fila de eventos de pagamento não prova, por si só, liquidação líquida no banco nem reembolso.

### Classificação e limites
- **P1 antes de produção:** existe uma capacidade oficial v2 para recuperar eventos que não chegaram pelo webhook, mas a aplicação ainda não a utiliza.
- A documentação foi consultada; não foram usadas credenciais reais, não foi feita chamada ao sandbox e não há evidência de pagamento perdido em produção.
- A fila v2 pode recuperar um pagamento efectuado mesmo quando a referência ficou órfã localmente, desde que o evento ainda esteja disponível e os `custom_fields` sejam preservados. Não resolve, por si só, referências órfãs que nunca foram pagas nem fornece consulta de estado da referência pela API v2 documentada.




### Seguimento de dependências — 01/01/2027
A auditoria npm de PR #290 reportou quatro avisos altos em `ws@8.23.0`. A investigação do lockfile identificou `ws` no ramo de `ink@7.1.1`, associado à dependência opcional `@laravel/multiplex`; `package.json` não declara `ws` directamente. A release oficial de `ws@8.23.4` corrige GHSA-8862-65x6-997w e GHSA-25qv-j4h4-x525; 8.23.2 corrige os dois avisos anteriores. O alvo mínimo confirmado para a linha 8.x é, portanto, 8.23.4. Issue #293 acompanha a actualização e regeneração do lockfile. Não foi alterada a dependência nem executado npm install nesta etapa.

## FIN-03 — idempotência de recibos em todos os pontos de entrada (30/12/2026)



#### Evidência adicional — pontos de entrada e desenho seguro
- O formulário central não envia chave; `GuardarReciboRequest` não a valida e `ReciboController::guardar()` chama `ReciboService::emitir()` sem identidade de operação.
- O contrato `FaturacaoGateway` e a fachada `FaturacaoGatewayService` também não aceitam/propagam chave.
- O recibo é imutável. Não se deve gravar chave/hash no documento depois da emissão. A solução deve usar registo de operação separado, tenant-scoped, com chave única, hash canónico dos parâmetros e `recibo_id`, criado/associado na mesma transacção da emissão.
- Atelier tem lock e campo `recibo_saldo_final_id`, mas não cobre a resposta perdida antes do chamador receber o ID. Estúdio associa o recibo ao projecto depois da chamada e também não tem identidade persistente de operação.
- A repetição com a mesma chave e payload deve devolver o recibo existente; a mesma chave com payload diferente deve dar conflito. A constraint única e a re-leitura transaccional devem resolver concorrência. Não usar cache como fonte de verdade.
- Issue #292 actualizada com estas evidências. Ainda não foi alterado código; a implementação exige migração aditiva, contrato compatível e testes de MySQL concorrente.

### Seguimento actualizado — 01/01/2027
A evidência foi reconfirmada na `main`: o contrato `FaturacaoGateway::emitirRecibo()` continua sem chave de operação e `ReciboService` não devolve um recibo anterior por repetição. O risco de resposta perdida/retry permanece por resolver. A implementação e os critérios de aceitação estão acompanhados na issue #292. Não marcar como corrigido até existir teste de retry pós-commit e concorrência real MySQL.


### Evidência confirmada
- `FaturacaoGateway::emitirRecibo()` não recebe chave de idempotência; `FaturacaoGatewayService` encaminha os argumentos directamente para `ReciboService::emitir()`.
- `ReciboService::emitirTipo()` valida saldo sob lock da factura e emite documento fiscal dentro de transacção, mas não procura uma operação anterior por chave. A tabela/modelo `recibos` não guardam chave nem hash da intenção de recebimento e não existe constraint única correspondente.
- O formulário central `Modules/Faturacao/resources/views/recibos/criar.blade.php` envia factura, valor, meio e mecanismo SAF-T, sem chave. `GuardarReciboRequest` também não a valida e `ReciboController::guardar()` chama directamente `ReciboService`.
- O Estúdio tem formulário e rota para registar pagamentos parciais; a request não exige chave e `FaturacaoEstudioService::registrarRecibo()` chama o Gateway sem uma identidade persistente da operação.
- O Atelier tem protecção parcial no pagamento final: bloqueia o pedido, verifica `recibo_saldo_final_id` e grava essa referência na mesma transacção. O teste `FaturacaoConcorrenciaTest` cobre a repetição com modelo desactualizado. Esta protecção específica não resolve o contrato geral nem os restantes chamadores.
- Os testes de recibos cobrem pagamentos parciais, saldo, excesso e isolamento entre empresas, mas não foi localizado teste HTTP que simule resposta perdida depois do commit e reenvio da mesma intenção com saldo ainda disponível.

### Cenário de risco
Se uma emissão parcial for confirmada na BD e a resposta HTTP se perder, repetir a submissão com o mesmo valor/meio pode criar outro recibo válido quando ainda existir saldo. O lock da factura serializa as emissões e impede excesso, mas não identifica que a segunda chamada é repetição da primeira. Não há prova de incidente real; a lacuna é estrutural e demonstrada pelo contrato e pelos pontos de entrada.

### Correcção central necessária
1. Definir uma chave obrigatória e estável por intenção de recebimento, gerada e persistida antes da submissão; não gerar uma nova chave automaticamente a cada GET/reload.
2. Calcular hash canónico incluindo empresa, cliente, tipo documental, factura (quando aplicável), valor em cêntimos, meio e mecanismo SAF-T.
3. Persistir chave/hash com unicidade por empresa e operação dentro da mesma transacção da emissão fiscal.
4. Repetição da mesma chave e payload devolve o recibo original; a mesma chave com payload diferente é rejeitada sem consumir numeração.
5. Propagar o contrato a `FaturacaoGateway`, `FaturacaoGatewayService`, formulário central, Estúdio e outros chamadores; manter toda a lógica fiscal em Faturação.
6. Testar retry HTTP após resposta perdida, chave reutilizada com payload alterado, duas chamadas concorrentes reais em MySQL, cadeia de hash/numeração e preservação de saldo. O teste deve provar um único recibo e um único movimento financeiro.



### Mapeamento completo dos chamadores — 02/01/2027
A pesquisa de código na `main` encontrou os chamadores de emissão do contrato:
- `Modules/Faturacao/Http/Controllers/ReciboController::guardar()` chama directamente `ReciboService::emitir()` e depende do `GuardarReciboRequest`; o formulário central não transporta uma chave persistente.
- `Modules/Atelier/Services/PedidoFaturacaoService::registarPagamentoFinal()` chama `FaturacaoGateway::emitirRecibo()` dentro de transacção e bloqueia o pedido. A associação `recibo_saldo_final_id` só é gravada depois de o gateway devolver o recibo; se a resposta se perder após o commit fiscal mas antes da associação, o retry pode voltar a entrar.
- `Modules/EstudioMusica/Services/FaturacaoEstudioService::registrarRecibo()` chama o gateway e associa depois o recibo ao projecto, também sem chave de negócio persistida.
- `FaturacaoGatewayService` apenas encaminha os argumentos para `ReciboService`. A pesquisa não identificou outro chamador de produção de `emitirRecibo()`; as restantes ocorrências encontradas são testes, documentação ou o método central.
- `emitirRegularizacao()` está exposto no contrato e encaminhado pela fachada, mas a pesquisa não encontrou consumidor de produção; existem chamadas directas em testes. Deve continuar no âmbito de desenho, mas não se deve afirmar que já há integração de negócio activa.

A compatibilidade exige decidir como evoluir o contrato sem deixar chamadas sem chave: tornar a chave obrigatória e actualizar todos os chamadores de produção/testes no mesmo conjunto de alterações, ou introduzir uma versão transitória explicitamente limitada a chamadas internas não repetíveis. Não aceitar uma chave gerada apenas dentro do método, porque isso não sobrevive a retry. Nenhum código foi alterado nesta revisão; não foram executados testes.

### Limites
A análise foi estática sobre contrato, serviço, modelo, migration, controlador, FormRequest, view e testes. Não foram executados testes nem emitidos recibos reais nesta ronda. A correcção não deve alterar documentos já emitidos nem tentar deduplicar retroactivamente sem evidência e política de reconciliação.


## PAY-05 — concorrência entre criação de pagamento e referência ProxyPay (01/01/2027)

### Sequência observada no código
1. `SubscricaoService::criarPagamento()` grava o pagamento local com estado `pendente` e sem referência externa.
2. `pedirReferenciaAoGateway()` chama `gerarReferencia()` no fornecedor fora de uma transacção/lock local.
3. `descartarPreparacaoAbandonada()` pode expirar pagamentos sem referência depois de `subscricoes.preparacao_abandonada_minutos` (mínimo 1; omissão 2).
4. Quando o gateway responde, `pedirReferenciaAoGateway()` actualiza `referencia_externa` e `payload_bruto` directamente, sem recarregar sob lock nem confirmar que pagamento e subscrição continuam elegíveis.
5. A rotina de reconciliação que descarta pagamentos sem referência também precisa de condição atómica e locks para não concorrer com a chamada externa.

### Consequência possível
Uma chamada externa lenta pode regressar depois de o pagamento local ter sido expirado ou a subscrição ter sido substituída/cancelada. O código pode então gravar uma referência utilizável num pagamento já expirado. Isto pode gerar cobrança órfã ou duas referências para uma mesma intenção. Não foi demonstrado incidente real nem executado teste concorrente nesta ronda.

### Correcção necessária
- Introduzir estado explícito de preparação/lease com token de operação e expiração, e não usar apenas `created_at` como prova de que a chamada morreu.
- Após resposta do gateway, abrir transacção, bloquear pagamento e subscrição, validar estado, empresa, subscrição e token da operação antes de persistir a referência.
- Se a referência remota regressar mas o pagamento já não for elegível, tentar cancelá-la imediatamente; se falhar, gravar pendência de cancelamento para reconciliação e alertar.
- Fazer a expiração/reconciliação com `SELECT ... FOR UPDATE` e condição de estado/ausência de referência dentro da mesma transacção.
- Testar atraso simulado do gateway maior que o limite de preparação, cancelamento concorrente, resposta após expiração e falha de cancelamento remoto, em MySQL real.

### Limites
Análise estática de `SubscricaoService::descartarPreparacaoAbandonada()`, `pedirReferenciaAoGateway()`, `criarPagamento()` e `ReconciliarPagamentosCommand`. Sem credenciais ProxyPay, sem cobrança real e sem prova de perda financeira.



### Reavaliação de segurança do script — 02/01/2027
A leitura integral de `scripts/verificar-migracoes.sh` confirmou um risco adicional à ausência de confirmação: na etapa 4 o script cria uma worktree, copia o mesmo `.env` da raiz e executa `migrate:fresh --force` dentro dela. Sem configuração de base isolada, a worktree pode atingir a mesma base MySQL da execução principal. A etapa opcional `DUMP_SQL` também executa `db:wipe --force` sem allowlist/guarda de ambiente. O facto de o driver ser MySQL não demonstra que a base é descartável. A correcção e os testes de bloqueio foram formalizados na issue #296. O script não foi executado.

## MIG-04 — segurança da migração de fotografias do Atelier (01/01/2027)

Ficheiro: `Modules/Atelier/database/migrations/2026_10_14_000002_atelier_mover_fotos_para_disco_privado.php`.

### Evidência no código
- A migração lê a origem com `readStream()` e chama `writeStream()`, mas não verifica o valor devolvido pela escrita.
- Depois fecha o stream e apaga a origem sempre que `$privado->exists($caminho)` devolve verdadeiro.
- A existência do destino não prova que a escrita terminou nem que o conteúdo está completo. Não há comparação de bytes/tamanho ou SHA-256.
- Se o destino já existir, a migração salta o ficheiro e mantém a origem; este caso não é a falha principal.
- As falhas que lançam excepção são registadas e a migração continua, mas uma escrita que devolva `false` ou deixe um destino parcial pode não lançar excepção e ainda assim satisfazer a verificação de existência.

### Correcção necessária
1. Validar que o stream de origem foi aberto correctamente.
2. Verificar o retorno de `writeStream()`; em falha, não apagar origem e remover/colocar em quarentena destino parcial.
3. Comparar tamanho e SHA-256 de origem e destino antes de apagar a origem.
4. Persistir um relatório de cada foto: movida, já existente, falhada, destino inválido, origem ausente; incluir IDs e caminho sem expor conteúdo pessoal nos logs.
5. Tornar a operação reexecutável e segura; validar que o controlador serve a cópia privada e que a cópia pública foi removida apenas após confirmação integral.
6. Criar testes com stream inválido, escrita false, destino parcial, hash divergente, destino já existente e sucesso integral.

### Limites
Análise estática da migration. Não foram examinados os ficheiros reais nem há evidência de que uma fotografia tenha sido perdida. Não executar novamente a migration nem apagar ficheiros para testar em produção.



### MIG-04 — acompanhamento em issue (02/01/2027)
A revisão da migration posterior `2026_12_01_000001_atelier_isolar_fotos_por_empresa.php` encontrou validação por SHA-256 e preservação das origens, mas ela não corrige retroactivamente uma cópia parcial que a migration de 14/10 já tenha colocado no disco privado e cuja origem pública já tenha apagado. A cadeia histórica completa deve ser testada; os testes actuais observados exercitam a migration de 01/12, não os caminhos de falha da migration de 14/10.
A vulnerabilidade potencial de apagar a origem pública após uma escrita não validada foi formalizada na issue #297. A correcção exige validar stream, retorno de escrita, tamanho e SHA-256 antes da eliminação da origem; destino pré-existente também precisa de validação, não apenas `exists()`. A issue inclui testes para falha parcial e reexecução segura. Não foram inspeccionadas fotos reais nem executada a migration.

### FLOW-01 — acompanhamento em issue (01/01/2027)
A lacuna entre retry com a mesma chave e reload que gera nova UUID foi formalizada na issue #295. A correcção deve persistir a intenção de recepção no servidor, reutilizar a chave após resposta perdida e permitir nova recepção parcial apenas como intenção explícita distinta. Exigir teste de resposta perdida/reload e concorrência MySQL.




## TEN-REL-02 — integridade relacional das compras (02/01/2027)

### Evidência confirmada na migration e nos modelos

A revisão da migration `2026_11_13_000030_create_fornecedores_compras_tables.php`, da migration `2026_11_13_000031_add_pagamentos_compras.php` e da migration `2026_11_14_000003_add_idempotencia_compra_pagamentos.php` confirmou:

- `compras` contém `empresa_id` e `fornecedor_id`, mas as FKs são independentes: `empresa_id → empresas.id` e `fornecedor_id → fornecedores.id`. Não existe FK composta que obrigue o fornecedor a ter o mesmo `empresa_id` da compra.
- `compra_linhas` contém `empresa_id`, `compra_id` e `produto_id`, também com FKs independentes. Não existe garantia relacional de que a compra e o produto referenciados pertencem à mesma empresa da linha.
- `compra_pagamentos` contém `empresa_id` e `compra_id`, com FKs independentes. O índice de idempotência é único por `(empresa_id, chave_idempotencia)`, mas não garante que `compra_id` pertença à mesma empresa.
- Os modelos `Compra`, `CompraLinha` e `CompraPagamento` usam `BelongsToTenant`, o que ajuda nas consultas Eloquent normais, mas não substitui uma constraint na base de dados contra inserts/updates directos, Query Builder, jobs ou outros caminhos que não apliquem o scope.

### Protecções existentes na aplicação

- `CompraService::criarRascunho()` procura fornecedor e produtos com filtro explícito por `empresa_id`, além de validar estado activo e controlo de stock. O caminho normal de criação não aceita fornecedor/produto de outro tenant.
- `CompraService::receber()` volta a carregar a compra por `empresa_id`, e selecciona os produtos das linhas com o mesmo filtro de empresa antes de movimentar stock.
- `CompraService::registarPagamento()` volta a carregar/bloquear a compra por `empresa_id` antes de registar o pagamento.
- Estas validações reduzem o risco nos fluxos observados, mas não tornam a base de dados auto-protectora. Uma linha criada por caminho alternativo pode ter `empresa_id` do tenant A e `compra_id` ou `produto_id` do tenant B; as FKs simples aceitam-na se ambos os IDs existirem.

### Avaliação e alcance

A lacuna é de integridade estrutural, não prova de exploração nem de dados actualmente corrompidos. Nesta ronda não foi feita consulta a uma base de dados real para procurar relações cruzadas, nem foram executados testes. A migration de produtos observada cria `empresa_id` e FK simples para empresas; não cria, nessa migration, índice único composto `(empresa_id,id)` necessário para ser alvo de FKs compostas.

### Correcção necessária antes de adicionar constraints

1. Inventariar todas as migrations posteriores e os drivers suportados para confirmar que não existe constraint composta acrescentada noutra migration.
2. Fazer diagnóstico read-only de relações cruzadas existentes: compra↔fornecedor, linha↔compra, linha↔produto e pagamento↔compra. Reportar IDs e empresas sem alterar dados.
3. Confirmar índices/constraints existentes e preparar índices únicos compostos `(empresa_id,id)` nas tabelas-pai necessárias.
4. Adicionar FKs compostas selectivas:
   - `compras(empresa_id, fornecedor_id) → fornecedores(empresa_id, id)`;
   - `compra_linhas(empresa_id, compra_id) → compras(empresa_id, id)`;
   - `compra_linhas(empresa_id, produto_id) → produtos(empresa_id, id)`;
   - `compra_pagamentos(empresa_id, compra_id) → compras(empresa_id, id)`.
5. Rever nulabilidade, nomes de índices, regras `ON DELETE`, dados legados e compatibilidade de migrations em MySQL e SQLite antes de aplicar.
6. Acrescentar testes negativos que tentem inserir/actualizar cada combinação cross-tenant directamente na BD, além de testes de regressão dos fluxos normais de compra, recepção, pagamento e idempotência.

### Limites

A revisão foi estática sobre migrations e modelos/serviço em `main`. Não se afirma que existam registos cross-tenant, nem que o risco tenha sido explorado. Não foram criadas migrations funcionais, executados testes ou alterados dados. O item continua **Pendente** e é acompanhado pela linha TEN-REL-02; não foi criada issue duplicada.


### TEN-REL-05 — reavaliação da pivot de recibos e comparação com pivot de facturas (02/01/2027)

A leitura integral de `Modules/EstudioMusica/database/migrations/2026_11_17_000001_proteger_vinculo_fatura_projeto_tenant.php` confirmou que a protecção de `projeto_musical_fatura` não é apenas MySQL: a migration cria triggers `BEFORE INSERT` e `BEFORE UPDATE` tanto para SQLite como para MySQL, depois de executar diagnóstico read-only que interrompe a migration se já existirem vínculos entre empresas diferentes. A anotação anterior que sugeria cobertura apenas MySQL deve ser considerada corrigida.

Em contraste, `Modules/EstudioMusica/database/migrations/2026_04_01_000012_create_projeto_musical_recibo_table.php` cria `projeto_musical_recibo` com FKs simples para projecto e recibo e unicidade do par, sem `empresa_id` nem trigger equivalente. A pivot de recibos continua, portanto, sem a mesma defesa estrutural observada na pivot de facturas.

A migration de protecção da pivot de facturas oferece um padrão de referência útil: validar dados existentes antes da instalação e proteger INSERT/UPDATE nos dois drivers. Não se deve copiar cegamente a implementação: para a pivot de recibos é necessário confirmar a coluna de tenant em `recibos`, o ciclo de vida e a política de eliminação, e testar que o trigger não bloqueia operações legítimas de arquivo/retificação.

**Estado:** TEN-REL-05 continua Pendente. Não foram criadas migrations, não foram executados testes e não foi consultada uma base real. A lacuna é estrutural; não há prova de vínculo cruzado actualmente gravado.


### TEN-REL-04 — sessões do Estúdio: validações HTTP e lacuna no serviço/BD (02/01/2027)

#### Estrutura da base de dados

A migration `Modules/EstudioMusica/database/migrations/2026_04_01_000005_create_sessoes_estudio_table.php` cria `sessoes_estudio` com `empresa_id` e FKs independentes para `sala_estudio_id`, `cliente_id`, `projeto_musical_id` (nullable) e `engenheiro_user_id` (nullable). Não cria FKs compostas nem triggers que imponham a mesma empresa entre a sessão e sala/cliente/projecto/engenheiro. O índice de agenda por sala e intervalo não é uma constraint de tenant.

A migration de `projetos_musicais` também liga empresa, cliente, produtor e engenheiro através de FKs individuais. A migration inicial de salas foi identificada como próxima dependência a verificar antes de desenhar as constraints finais; não assumir ainda que todos os pais têm índices compostos adequados.

#### Protecções confirmadas no fluxo HTTP

- `GuardarSessaoEstudioRequest` limita sala a `empresa_id` do utilizador, activa e não apagada.
- Limita cliente a `empresa_id` do utilizador e não apagado.
- Limita projecto a mesma empresa e ao mesmo `cliente_id` da sessão, não apagado e não cancelado.
- Limita engenheiro a utilizador da mesma empresa e activo.
- O controller usa este FormRequest para `store()`; as listagens de equipa também filtram explicitamente por `empresa_id`.
- O model `SessaoEstudio` usa `BelongsToTenant`; as consultas Eloquent normais ficam sujeitas ao tenant scope.

#### Lacuna no serviço e risco residual

`AgendamentoService::criarSessao(array $dados)` volta a carregar/bloquear a sala através de `SalaEstudio::query()`, verifica se está activa e valida conflito de agenda. Contudo, não volta a validar explicitamente cliente, projecto, correspondência projecto↔cliente ou engenheiro. A criação da sessão depende de o caller ter passado previamente por `GuardarSessaoEstudioRequest`. Um novo caller interno, job ou comando que invoque directamente o serviço pode contornar as regras de propriedade e a regra de que o projecto tem de pertencer ao cliente indicado.

O tenant trait ajuda a fixar `empresa_id` na sessão e a filtrar consultas, mas não garante a correspondência das FKs. Assim, a protecção HTTP observada é boa para o caminho web normal, porém a defesa não está centralizada no serviço e não está imposta na BD. Não foi demonstrado um bypass HTTP nem uma relação cruzada existente.

#### Cobertura de testes encontrada

`Modules/EstudioMusica/tests/Feature/SessoesHttpTest.php` cobre:
- criação de sessão associada a projecto e engenheiro;
- rejeição de projecto de outro cliente, cancelado ou apagado;
- fluxos de check-in/check-out, reagendamento e faturação.

Na pesquisa estática realizada não foi localizada cobertura negativa dedicada para sala/cliente/projecto/engenheiro de outra empresa nem testes que tentem inserir/actualizar relações cruzadas directamente na BD. Isto descreve o que foi localizado, não prova ausência absoluta de testes noutras suites.

#### Correcção recomendada

1. Antes de alterar schema, diagnosticar relações cruzadas existentes para sessões e projectos (empresa da sessão vs sala/cliente/projecto/engenheiro; empresa do projecto vs cliente/produtor/engenheiro).
2. Reforçar `AgendamentoService::criarSessao()` para validar todos os IDs no tenant do próprio registo e confirmar `projeto.empresa_id = sessao.empresa_id` e `projeto.cliente_id = sessao.cliente_id`; não confiar exclusivamente no FormRequest.
3. Avaliar se as operações de reagendar/check-in/check-out/cancelar precisam de locks e re-leitura tenant explícita dentro do próprio serviço, para que a regra não dependa do controller que invoca.
4. Adicionar índices únicos compostos nos pais e constraints compostas para sala, cliente e projecto. Para utilizadores, confirmar a estrutura real de pertença à empresa e se `users.empresa_id` é a chave autoritativa ou se existe associação/pivot multiempresa; não criar FK composta assumindo uma coluna sem validar.
5. Tratar as FKs nullable de projecto/engenheiro sem alterar o comportamento de sessões avulsas.
6. Acrescentar testes negativos no nível HTTP, serviço e base de dados para todos os pares, em SQLite e MySQL.

**Estado:** TEN-REL-04 continua Pendente. A evidência foi obtida por leitura estática de migrations, FormRequest, controller, serviço, modelos e teste HTTP. Não foram executados testes nem consultada base de dados real.


#### Confirmação adicional — tabela de salas

A migration `2026_04_01_000002_create_salas_estudio_table.php` confirma que `salas_estudio` tem FK simples `empresa_id → empresas.id` e índice `(empresa_id, ativa)`, mas não índice único `(empresa_id,id)`. Portanto, antes de adicionar FK composta de `sessoes_estudio(empresa_id,sala_estudio_id)`, será necessário criar a chave única composta compatível no pai e verificar primeiro que não existem referências cruzadas. A sala também tem soft delete; a constraint deve preservar o histórico de sessões sem confundir apagamento lógico com remoção física.


### TEN-REL-03 — pedidos do Atelier: integridade de cliente, medida, responsável, produtos e documentos (02/01/2027)

#### Estrutura confirmada nas migrations

A leitura de `2026_04_01_000004_create_atelier_pedidos_table.php` confirmou que `atelier_pedidos` possui `empresa_id` e FKs individuais para:
- `cliente_id → clientes.id`;
- `medida_id → atelier_medidas.id` (nullable);
- `responsavel_id → users.id` (nullable);
- `recibo_sinal_id` e `recibo_saldo_final_id → recibos.id` (nullable);
- `fatura_id → faturas.id` (nullable).

A migration `2026_12_07_000005_add_saft_product_mapping_to_atelier_pedidos.php` acrescenta `produto_faturacao_id → produtos.id` como FK simples. Não foi observada, nestas migrations, constraint composta nem trigger que garanta que as referências pertencem à empresa do pedido.

A migration `2026_04_01_000003_create_atelier_medidas_table.php` cria `atelier_medidas(empresa_id, cliente_id, registado_por_id)` com FKs individuais e índice `(empresa_id, cliente_id)`, sem FK composta que obrigue cliente e medida à mesma empresa. A migration `2026_04_01_000006_create_atelier_pedido_materiais_table.php` liga material ao pedido por `pedido_id`; a migration de 7 Dezembro acrescenta `produto_faturacao_id` com FK simples, sem `empresa_id` próprio. O material herda a empresa pelo pedido, mas a BD não obriga o produto referenciado a pertencer a essa empresa.

#### Protecções do caminho HTTP inspeccionado

`GuardarPedidoRequest` valida:
- cliente da empresa autenticada;
- produto de serviço da empresa, activo e com classificação/código SAF-T exigidos;
- medida da empresa e do mesmo cliente escolhido para o pedido;
- responsável com `empresa_id` igual ao do utilizador autenticado;
- cada produto de material da empresa, activo e classificado como produto SAF-T.

`PedidoController::guardar()` utiliza os dados validados e cria pedido, materiais e referências de fotos dentro de uma transacção. O model `Pedido` usa `BelongsToTenant`, que fixa o tenant do pedido nos fluxos Eloquent normais. A acção `atualizarProdutoMaterial()` volta a validar o produto contra a empresa do pedido antes de actualizar o material.

#### Limites identificados

- A validação está concentrada no FormRequest/controller; não foi identificado um serviço de domínio central para criação que volte a verificar todas as relações. Um novo caller interno, job, comando ou escrita directa pode omitir as mesmas regras.
- As FKs simples não impedem pedido da empresa A ligado a cliente, medida, responsável, produto, fatura ou recibo da empresa B, desde que os IDs existam.
- A pivot/filhos de materiais não têm `empresa_id` próprio; a sua integridade de tenant depende da relação com o pedido e da validação do produto no momento de criação/actualização.
- As referências fiscais são especialmente importantes: não se deve acrescentar constraints sem confirmar a coluna `empresa_id` e a chave composta correspondente em `faturas` e `recibos`, e sem respeitar a imutabilidade e o ciclo de vida fiscal.
- A relação `medida_id` deve respeitar simultaneamente a empresa e o cliente do pedido, não apenas a empresa.

#### Testes encontrados e lacunas

A pesquisa estática não localizou testes negativos dedicados para cada combinação de pedido com cliente, medida, responsável, produto, fatura, recibo e material de outra empresa, nem testes de inserção/actualização directa na BD que tentem violar essas relações. Não se conclui ausência absoluta de cobertura sem revisão de todas as suites. Não foram executados testes nesta ronda.

#### Correcção recomendada

1. Criar diagnóstico read-only de relações cruzadas existentes: pedido↔cliente, pedido↔medida (incluindo cliente da medida), pedido↔responsável, pedido↔produto de serviço, pedido↔fatura/recibos, material↔pedido e material↔produto.
2. Reforçar uma camada de serviço de domínio para criação/actualização do pedido, reutilizada por HTTP, jobs e comandos, validando explicitamente todos os IDs contra `empresa_id` do pedido; validar também que a medida pertence ao mesmo cliente.
3. Confirmar como `users` representa pertença a empresas antes de definir FK composta para responsável (coluna `empresa_id` vs associação multiempresa).
4. Confirmar índices únicos compostos nos pais e acrescentar constraints compostas onde suportadas e semanticamente correctas. Para materiais, considerar trigger/constraint que compare o produto com a empresa do pedido, uma vez que a tabela filha não contém `empresa_id`; não duplicar tenant sem necessidade.
5. Para faturas/recibos, usar a empresa do documento como parte da relação e preservar as regras de nulabilidade e `ON DELETE SET NULL` existentes; validar que a constraint não interfere com correcções fiscais legítimas.
6. Acrescentar testes negativos HTTP, serviço e BD para todas as referências e drivers suportados, além de regressão de criação, edição, materiais, fotos e faturação.

**Estado:** TEN-REL-03 continua Pendente. A revisão foi estática sobre migrations, models, FormRequest, controller e pesquisa de testes. Não foi consultada base de dados real, não foram criadas migrations funcionais e não foram executados testes.


#### Extensão da revisão — fotos, provas e CRM do Atelier

A leitura adicional das migrations confirmou três situações distintas:

- `atelier_pedido_fotos` contém apenas `pedido_id` e não duplica `empresa_id`. Esta escolha é coerente com a regra de que a foto só existe através do pedido; a protecção de tenant deve ser garantida no pedido e no acesso ao ficheiro. Não é necessário adicionar tenant redundante à foto sem uma necessidade concreta.
- `atelier_provas` contém `empresa_id` e `pedido_id`, mas as FKs são independentes. Aqui existe a mesma lacuna estrutural: uma prova pode, por escrita directa, ser criada com empresa A e pedido da empresa B, se ambos os IDs existirem. A futura constraint deve ligar `atelier_provas(empresa_id,pedido_id)` a `atelier_pedidos(empresa_id,id)`, após diagnóstico e índice composto no pai.
- `atelier_clientes_crm` contém `empresa_id` e `cliente_id`, sendo `cliente_id` único global. A unicidade global impede duas linhas CRM para o mesmo cliente, mas não prova que `empresa_id` da linha corresponde à empresa proprietária do cliente. A FK composta continua relevante para consistência, embora a unicidade global já evite duplicação por tenant.

As fotos não foram classificadas como defeito de FK cross-tenant autónomo porque não têm coluna de empresa e herdam o pedido. A rota/controlador de ficheiros continua a precisar de validar propriedade do pedido e caminho físico, matéria que permanece acompanhada separadamente em MIG-04/FLOW-07.


### TEN-REL-06 — documentos fiscais: faturas, séries, recibos, notas e linhas (02/01/2027)

#### Estrutura de base de dados confirmada

Migrations consultadas:
- `2026_03_01_000001_create_series_table.php`: `series` contém `empresa_id` e unicidade `(empresa_id,tipo_documento,ano,prefixo)`.
- `2026_03_01_000004_create_faturas_table.php`: `faturas` contém `empresa_id`, `serie_id` e `cliente_id`, com FKs individuais. A unicidade do número é `(serie_id,numero_sequencial)`; não obriga por si só a série e o cliente a pertencerem à empresa da fatura.
- `2026_03_01_000005_create_fatura_linhas_table.php`: cada linha tem FK para fatura e FK opcional para produto, sem `empresa_id` nem garantia composta de que o produto pertence à empresa da fatura.
- `2026_03_01_000006_create_notas_credito_debito_table.php`: notas têm FKs individuais para empresa, série, cliente e fatura de origem. Não foi observada constraint composta a exigir correspondência entre nota, série, cliente e fatura original.
- `2026_03_01_000007_create_notas_credito_debito_linhas_table.php`: linhas ligam à nota por FK simples. A associação à linha original da fatura, quando usada, carece de validação de pertença ao documento de origem no serviço.
- `2026_03_01_000008_create_recibos_table.php`: recibos têm FKs individuais para empresa, série, cliente e fatura opcional; não há constraint composta visível que garanta a correspondência entre essas referências.
- `2026_10_09_000010_endurecer_imutabilidade_linhas_series_e_fks.php`: cria triggers MySQL/SQLite que impedem inserir/alterar/apagar linhas de documentos já emitidos e impede retrocesso/exclusão de séries utilizadas. Em MySQL, altera FKs de empresa de faturas, séries, notas e recibos de CASCADE para RESTRICT. Esta migration reforça imutabilidade, mas não estabelece igualdade de tenant entre documento e referências.

#### Validações encontradas nos serviços

- `FaturaService::criarRascunhoTipo()` exige cliente da mesma empresa, chama `GuardaEmissao::garantirTenant()` e `ValidacaoLinhas::validar()` com o ID da empresa antes de criar rascunho e linhas. A emissão volta a carregar a fatura por empresa, bloqueia a linha e usa a série obtida pelo serviço de numeração.
- `FaturaService::atualizarRascunho()` repete a validação do cliente e das linhas antes de alterar o rascunho. A emissão é transaccional, serializada por lock e idempotente para a mesma fatura.
- `ReciboService::emitirTipo()` resolve cliente com filtro de empresa e, quando existe `fatura_id`, chama validação própria da fatura antes de criar e numerar o recibo. O serviço centraliza a emissão, assinatura e cadeia fiscal. A emissão RC com AGT activa permanece bloqueada pela divergência documental/schema já registada; não se deve contornar esse bloqueio.
- `NotaCreditoDebitoService` aplica validações de documento de origem, cliente, linhas e limites de crédito, incluindo lock da fatura original para serializar notas concorrentes. A revisão integral de todos os métodos públicos e todos os chamadores continua necessária antes de desenhar a migration final.
- A migration de imutabilidade cria triggers para as linhas de faturas e notas, mas os triggers verificam estado do documento pai, não a correspondência de tenant de todas as FKs.

#### Riscos e limites

1. Escrita directa na BD, novo job/caller ou código que contorne os serviços pode ligar documento de uma empresa a cliente/série/fatura/produto de outra empresa, porque as FKs individuais só garantem existência.
2. As linhas de fatura não têm `empresa_id`; o produto opcional é uma referência secundária que deve pertencer à empresa da fatura. A cadeia de propriedade passa pela fatura.
3. A nota de crédito/débito deve referir fatura da mesma empresa e cliente, e série do tipo/documento e empresa correctos. Linhas de crédito devem referir linhas da fatura de origem, quando aplicável.
4. O recibo com fatura associada deve coincidir em empresa e cliente; a série também deve pertencer à empresa e ao tipo documental correcto.
5. Não se deve adicionar `empresa_id` redundante às tabelas de linhas só para facilitar constraints sem antes avaliar triggers ou chaves compostas. A imutabilidade fiscal e o comportamento de anulação/RESTRICT têm de ser preservados.
6. A unicidade actual `(serie_id,numero_sequencial)` protege contra duplicação de número na série, mas não substitui a correspondência empresa↔série.

#### Cobertura de testes localizada

- `VerificarCadeiaMultiEmpresaTest` cobre cadeia/assinatura por empresa e uso da chave de cada empresa; não é um teste de constraints cross-tenant nas FKs.
- `EmissaoSegurancaTest`, `ValidacaoLinhasTest`, `CadeiaFiscalTest`, `SafTPreValidacaoTest` e outros testes exercitam serviços e regras fiscais. A pesquisa desta ronda não confirmou uma matriz completa de tentativas de INSERT/UPDATE directos para todas as combinações de FKs cross-tenant em MySQL e SQLite.
- Não foram executados testes nesta ronda e não foi consultada base de dados real. Não foi demonstrada existência de documentos fiscais cruzados.

#### Correcção recomendada

1. Criar diagnóstico read-only que liste, sem alterar dados, faturas com série/cliente de outra empresa; linhas com produto de outra empresa; notas com série/cliente/fatura de outra empresa; linhas de nota ligadas a linhas de outra fatura; recibos com série/cliente/fatura de outra empresa.
2. Confirmar índices únicos compostos `(empresa_id,id)` nas tabelas-pai necessárias e verificar compatibilidade/ordem de criação das migrations em MySQL e SQLite.
3. Adicionar FKs compostas onde o schema e os drivers suportem sem quebrar dados existentes: documento↔série, documento↔cliente, nota↔fatura, recibo↔fatura, linha↔produto e linha de nota↔linha de fatura.
4. Onde FK composta não for viável ou alterar a semântica de nulabilidade, avaliar triggers BEFORE INSERT/UPDATE em ambos os drivers, com mensagens e testes explícitos.
5. Antes de aplicar constraints, executar diagnóstico e bloquear a migration com relatório claro se existirem associações inválidas; nunca corrigir automaticamente empresa, cliente, série ou documento de origem.
6. Criar testes negativos de escrita directa para cada relação, além de testes de emissão normal, notas parciais/totais, recibos, adiantamentos/abatimentos, anulação de rascunhos, imutabilidade pós-emissão e cadeia de hash.
7. Preservar o bloqueio actual de RC com AGT activa, a numeração sem lacunas, assinatura/hash, snapshots fiscais e exportação SAF-T.

**Estado:** TEN-REL-06 — diagnóstico estático documentado; correcção estrutural pendente. Nenhuma migration funcional ou alteração de dados foi realizada.


#### Revisão adicional — abatimentos de adiantamentos e origem das linhas de NC

A revisão das migrations posteriores identificou defesas já implementadas que devem ser preservadas e não duplicadas:

- `adiantamento_abatimentos` tem `empresa_id`, FA, FT, valor em cêntimos e chave idempotente única por empresa. A migration `2026_11_10_000025_integridade_abatimentos_e_fks_fiscais.php` cria triggers INSERT em MySQL e SQLite que obrigam FA e FT a serem documentos diferentes e ambos pertencerem à empresa indicada. Também cria triggers de imutabilidade UPDATE/DELETE nos dois drivers. Esta relação já tem defesa DB específica; não deve ser classificada como uma lacuna equivalente às FKs simples de faturas/recibos.
- `AbatimentoAdiantamentoService` volta a carregar FA e FT filtradas por empresa e bloqueia ambas por ordem de ID; valida tipos FA/FT, estado emitido, mesmo cliente, saldo recebido/disponível e idempotência. Com AGT activa, bloqueia a operação enquanto não estiver homologada. A migration de triggers protege a empresa indicada, mas não substitui os testes de negócio sobre disponibilidade e limites.
- `notas_credito_debito_linhas.fatura_linha_id` foi acrescentado pela migration `2026_12_03_000001_endurecer_linhas_notas_credito.php` com FK simples e RESTRICT, mais unicidade `(nota_credito_debito_id,fatura_linha_id)`. A FK garante que a linha de origem existe, mas não garante sozinha que a linha pertence à fatura indicada na nota, nem que a fatura original pertence à mesma empresa/cliente da nota. O serviço verifica a pertença da linha à fatura original em `garantirLimitePorLinha()`; continua a faltar defesa DB equivalente para escrita directa.
- A migration de Dezembro recria triggers de imutabilidade das notas e respectivas linhas para SQLite e MySQL. Qualquer nova migration de integridade deve preservar esses triggers e a imutabilidade pós-emissão.

**Ajuste de prioridade:** abatimentos FA→FT passam a ser considerados protegidos por triggers de tenant e imutabilidade já existentes; prioridade de endurecimento estrutural fica concentrada nas relações documento↔série/cliente/origem e linha↔produto/linha original. Não foi identificada necessidade de criar outra protecção redundante para abatimentos.


### TEN-REL-07 — submissões e evidências de comunicação com a AGT (02/01/2027)

#### Estrutura e identidade da submissão

A migration `2026_10_14_000013_create_agt_submissoes_table.php` cria `agt_submissoes` com `empresa_id`, identidade polimórfica `documento_type/documento_id`, número documental, estado, UUID, requestID, tentativas, erros e timestamps. A unicidade `(documento_type,documento_id)` impede criar duas submissões para a mesma identidade polimórfica; existe índice `(empresa_id,estado)` e índice de `request_id`.

A tabela não tem FK directa para o documento porque a relação é polimórfica (Fatura, NotaCreditoDebito ou Recibo). Também não tem constraint/trigger que obrigue `agt_submissoes.empresa_id` a coincidir com a empresa do documento. A unicidade actual não fecha esta lacuna. Não foi demonstrado registo inconsistente em produção.

A migration inicial declara FK `empresa_id → empresas` com CASCADE. A migration `2026_11_10_000025_integridade_abatimentos_e_fks_fiscais.php` altera essa FK para RESTRICT no ramo MySQL, em linha com retenção fiscal. No ramo SQLite, a migration não altera a FK de `agt_submissoes`; mantém-se a diferença entre drivers. O script de verificação MySQL já inclui `agt_submissoes` na lista de tabelas cuja FK deve ser RESTRICT. Se SQLite for apenas driver de teste, a diferença deve ficar explícita e a política de retenção deve ser provada em MySQL; se for driver suportado em produção, a paridade precisa de correcção específica.

#### Protecções existentes no serviço

- `AssinavelAgt` cria a submissão após a emissão do documento, usando a classe morph e o ID do documento; o job é despachado `afterCommit`.
- `AgtSubmissaoService::carregarDocumento()` aceita apenas Fatura, NotaCreditoDebito e Recibo, procura o documento com `empresa_id` explícito e valida que `documento_no` coincide. Documento inexistente, de outra empresa ou com número divergente bloqueia o envio.
- O envio agrupa por empresa, usa lock de cache por empresa, limita lotes e conserva UUID/timestamp/hash do payload em retries de transporte. A migration `2026_11_01_000017_add_payload_hash_to_agt_submissoes.php` acrescenta SHA-256 para impedir reutilização do UUID com conteúdo diferente.
- O serviço agrupa consultas por empresa e requestID, valida que UUID/requestID/empresa são únicos no grupo e verifica novamente a identidade documental antes de aplicar o estado final.
- Estados AGT são separados do documento fiscal imutável. Só `valido` representa confirmação fiscal; `enviado` significa apenas que o pedido foi recebido. Erros, rejeições, cancelamento AGT e divergências exigem tratamento próprio.
- O reenvio manual preserva UUID em falha de transporte e só gera UUID novo para erro local/estrutura ou payload divergente; quando o payload diverge, exige confirmação humana de que o documento não consta no portal AGT.

#### Lacunas e limites

1. A relação polimórfica não permite FK convencional, mas falta defesa DB equivalente que confirme empresa e documento no INSERT/UPDATE. Uma submissão pode, por escrita directa, apontar para documento de outra empresa; o serviço bloqueia o envio quando o resolve, mas o registo inconsistente continua na tabela.
2. O estado da submissão é mutável e contém evidência operacional de comunicação. Não foi localizada uma trilha append-only completa de cada transição/resposta HTTP; o campo `erros` é substituído ao longo do ciclo. Logs e estado actual não substituem necessariamente um histórico fiscal/operacional imutável.
3. A FK RESTRICT tem paridade confirmada no MySQL pelo script, mas não na migration SQLite. A política de retenção deve ser explicitamente testada em ambos os drivers declarados como suportados.
4. A consulta de estados preserva requestID e verifica identidade antes de aplicar resultados. É necessário garantir por testes concorrentes que uma resposta antiga nunca substitui estado final/decisão manual mais recente; a suite já tem testes de concorrência e actualizações condicionais em áreas do serviço, mas esta ronda não confirmou cobertura exaustiva para todas as transições.
5. A relação por número documental/requestID é operacionalmente sensível: números iguais podem existir em empresas diferentes. O agrupamento actual inclui empresa e requestID; qualquer índice ou reconciliação deve manter essa partição por NIF/empresa.
6. O comando de reenvio aceita ID de submissão em contexto CLI global. Não é endpoint HTTP; qualquer futura interface tenant deve validar empresa e permissão explicitamente, sem expor o modelo global directamente.

#### Correcção recomendada

1. Criar diagnóstico read-only de submissões cujo documento polimórfico não existe, cuja empresa diverge, cujo número diverge, ou cujo tipo morph não está na lista permitida.
2. Criar protecção DB compatível com MySQL e SQLite para INSERT/UPDATE de `agt_submissoes`, validando `documento_type`, `documento_id` e `empresa_id` contra a tabela documental correspondente. Avaliar triggers separados por tipo ou estratégia equivalente; não criar FK polimórfica fictícia.
3. Preservar unicidade por tipo/ID e avaliar constraint/índice adicional apenas se necessário; não mudar a chave de idempotência sem prova de impacto.
4. Resolver a política SQLite: alinhar FK de empresa com RESTRICT numa migration segura ou declarar SQLite apenas como driver de teste e cobrir a retenção em MySQL. Não enfraquecer RESTRICT no MySQL.
5. Avaliar tabela de histórico append-only para transições e respostas relevantes (estado anterior/novo, requestID, UUID, hash do payload, código/resultado, timestamp, origem job/comando e actor quando humano), sem copiar segredos, credenciais ou payloads sensíveis desnecessários.
6. Acrescentar testes negativos DB de empresa/documento cruzados para Fatura, Nota e Recibo; testes de tipo morph desconhecido, documento inexistente e número divergente; testes de retenção; e concorrência de resposta final vs. timeout/reenvio.
7. Preservar a regra de que apenas estado AGT `valido` confirma validação; nunca inferir validação a partir de HTTP 200 ou `enviado`.

**Estado:** TEN-REL-07 — diagnóstico estático documentado; correcção estrutural e eventual histórico de transições pendentes. Não foi consultada base de dados real, não foram executados testes nem alterados documentos fiscais/submissões.


### TEN-REL-08 — arquivo histórico de chaves públicas e artefactos SAF-T (02/01/2027)

#### Arquivo histórico de chaves públicas

Inspeccionados:
- `Modules/Faturacao/database/migrations/2026_11_14_220000_create_faturacao_chaves_publicas_table.php`
- `Modules/Faturacao/app/Services/AssinaturaFiscalService.php`
- `Modules/Faturacao/app/Console/VerificarChavesCommand.php`
- `Modules/Faturacao/tests/Feature/ChavesVerificacaoTest.php`
- `docs/CHAVES.md` e secção H10 de `docs/homologacao-agt.md`.

Garantias confirmadas:
- A chave privada não é guardada na tabela; a tabela contém PEM público e fingerprint SHA-256.
- A unicidade `(empresa_id,versao)` impede duas chaves arquivadas na mesma versão da empresa.
- O serviço usa `insertOrIgnore` e compara o fingerprint existente; uma versão reutilizada com outra chave causa excepção.
- O serviço verifica o fingerprint quando lê a chave histórica.
- FT, NC/ND e recibos guardam `chave_versao`; submissão AGT e pré-validação SAF-T procuram a chave exacta da empresa/versão.
- O comando `faturacao:verificar-chaves` verifica chaves RSA, partilha entre empresas, permissões, versões históricas em falta e divergência com a chave instalada.
- Os testes localizados cobrem assinatura JWS, payload adulterado, chave errada, isolamento entre empresas, reutilização de versão, rotação e permissões POSIX. Não foram executados nesta auditoria.

Lacunas:
1. A migration cria `empresa_id` como unsignedBigInteger, mas não declara FK para `empresas`; também não foram encontradas migrations posteriores com FK ou triggers. A unicidade não impede arquivo órfão se uma empresa for eliminada fisicamente.
2. A imutabilidade por versão é aplicada no serviço, não pela BD. A tabela não tem trigger de UPDATE/DELETE nem FK/RESTRICT documentada. Uma escrita directa, script administrativo ou credencial DB com permissões amplas pode alterar/remover PEM/fingerprint histórico.
3. A verificação do fingerprint detecta PEM alterado quando é lido, mas não evita a alteração nem cria histórico da alteração. A defesa deve existir na BD e no modelo de permissões operacionais.
4. A chave pública histórica não é segredo, mas é evidência necessária para validar documentos antigos. Backup/restauro da tabela tem de permanecer consistente com os documentos e versões; não basta guardar apenas as chaves privadas actuais.
5. O âmbito jurídico da chave documental, provisionamento, comunicação e rotação continuam dependentes de confirmação normativa/HML (H10); esta auditoria não altera esse estado.

#### Artefactos SAF-T e armazenamento

- `GerarSafTJob` grava XML e JSON de metadados no disco `local`, cujo root é `storage/app/private`; não usa o disco público.
- Os caminhos incluem `faturacao/saft/{empresa_id}`, com subpastas `historico`, `meta` e `rejeitados`.
- Os metadados registam empresa, período, estado, SHA-256 do XML, tamanho, versão/nome/hash do XSD e erros. Versões publicadas anteriores são movidas para `historico/`; versões rejeitadas/sem validação ficam em `rejeitados/` e não são publicadas.
- O job usa `ShouldBeUnique` por empresa/período e documenta a exigência de `retry_after` superior ao timeout.

Lacunas operacionais observadas:
1. O disco local está configurado com `throw=false`; o job não verifica explicitamente o retorno de `put()` nem de `move()`. Uma falha de storage pode deixar metadados/artefactos incompletos ou a versão anterior deslocada sem publicação nova. Não foi demonstrada falha real.
2. A gravação de XML, metadados e movimentação da versão anterior não é uma transacção atómica. Falta um estado durável de publicação/reconciliação que permita recuperar de interrupção entre operações.
3. Os metadados JSON são gravados ao lado do XML, mas não foi localizada uma tabela de catálogo que registe versões, proprietário, estado e hashes nem um reconciliador BD↔filesystem. O plano já acompanha este risco em OPS-04.
4. O disco `local` é privado por configuração, mas em implantação com múltiplas instâncias precisa de volume partilhado/persistente ou storage compatível; o risco de divergência entre instâncias permanece registado em OPS-06.
5. Nesta ronda não foi localizado um controlador específico de download SAF-T para verificar autorização e empresa. Não concluir que não existe qualquer rota de download sem revisão completa de rotas/controllers; marcar como verificação pendente.

#### Acções recomendadas (DOC-08/DOC-09/OPS-04/OPS-06)

1. Adicionar FK de `faturacao_chaves_publicas.empresa_id` com política de retenção explícita (preferencialmente RESTRICT, alinhada com documentos fiscais), com migração que detecte órfãos antes de aplicar e testes MySQL/SQLite.
2. Tornar o arquivo append-only na BD: bloquear UPDATE/DELETE por triggers nos drivers suportados, ou estabelecer privilégios DB dedicados que impeçam alteração/apagamento; preservar mecanismo controlado de recuperação sem reescrever versões.
3. Criar diagnóstico read-only para documentos finais sem chave histórica íntegra e registos do arquivo órfãos/inconsistentes; produzir relatório por empresa/versão e fingerprint.
4. Definir backup cifrado, separado da base de dados, para chaves privadas e backup consistente da tabela de chaves públicas; testar restauro e validação de documentos de versões antigas.
5. Alterar o job SAF-T para verificar retorno de `put/move`, usar staging + publicação atómica quando suportada e registar falhas duráveis; criar reconciliador de artefactos e metadados sem apagar automaticamente evidências.
6. Concluir revisão das rotas de download e provar autorização por tenant, sem expor paths internos; verificar integridade/hash no momento de disponibilização.
7. Não remover bloqueios XSD/AGT nem inferir homologação a partir do arquivo de chaves ou dos testes internos.

**Estado:** TEN-REL-08 — diagnóstico estático documentado. Não foram consultados dados reais, executados testes, alteradas chaves, modificados artefactos SAF-T ou aplicadas migrations.


#### Revisão complementar — endpoint de download SAF-T

A revisão posterior do controlador corrigiu a incerteza inicial sobre a existência de rota:
- `Modules/Faturacao/routes/web.php` coloca as rotas SAF-T sob `auth`, `tenant`, subscrição activa, serviço Faturação e `permission:faturacao.fiscal.gerir`.
- `SafTExportController::empresaId()` exige utilizador com `empresa_id`; a listagem e o download constroem o caminho exclusivamente com esse ID.
- `descarregar()` restringe o nome a padrão SAF-T, exige XML e JSON de metadados, e só disponibiliza estado `validado_xsd` com `xsd_referencia_1_01_01_verificada=true`. Não aceita path arbitrário nem usa disco público.
- Portanto, a fronteira tenant e a autorização estão presentes no caminho inspeccionado; não foi demonstrada exposição cross-tenant.

**Lacuna adicional:** os metadados contêm `sha256` e `tamanho_bytes`, mas `SafTExportController::descarregar()` não compara esses valores com o ficheiro XML antes de o servir. A validação XSD foi feita na geração, não prova que o ficheiro em disco permaneceu intacto até ao download. A correção recomendada é validar tamanho e SHA-256 no download (ou num serviço central de artefactos), falhar fechado e registar a discrepância sem apagar o ficheiro. Não foi localizado teste dedicado que prove download com ficheiro adulterado ou tenant cruzado; não foram executados testes nesta auditoria.


### TEN-REL-09 / OPS-AGT-01 — ciclo de consulta de estados das submissões AGT (02/01/2027)

Revisão estática de `Modules/Faturacao/app/Services/AgtSubmissaoService.php`, `AgtSubmissao`, migrations de `agt_submissoes`, comandos e testes.

**Controlos confirmados:**
- A tabela separa o estado de comunicação AGT dos documentos fiscais imutáveis; a identidade polimórfica tem unicidade em `(documento_type, documento_id)`.
- O UUID e timestamp originais são preservados em retry de transporte; o SHA-256 do payload impede reutilizar o UUID com conteúdo reconstruído diferente.
- Um `request_id` existente impede reenvio como nova submissão; o comando de reenvio exige confirmação humana quando o payload diverge.
- A consulta valida empresa, UUID, requestID e identidade documental antes de aplicar o resultado. Estados desconhecidos/inconsistentes ficam em intervenção, sem inferir validade.
- Apenas `documentStatus=V` resulta em estado `valido`; os documentos fiscais originais não são alterados.

**Lacuna operacional confirmada:**
- `consultarEstados()` carrega todas as submissões elegíveis com `get()` e só depois agrupa em memória por empresa/requestID. Ao contrário de `enviarEmpresa()`, que limita cada lote com `agt.lote_maximo`, a consulta não tem limite, cursor nem processamento por grupos paginados. O risco é consumo crescente de memória e atraso do backlog quando o volume aumenta; não foi medido volume real nem demonstrada falha de produção.
- Não foi identificado lock distribuído específico por empresa/requestID no ciclo de consulta. A consulta pode ser executada por mais de uma instância agendada em simultâneo; a necessidade/impacto deve ser validada e coberta por teste antes de introduzir lock.
- As mudanças de estado são guardadas na linha corrente; não existe nesta tabela um histórico append-only de cada transição e resposta. Logs operacionais existem em alguns caminhos, mas não substituem um trilho estruturado completo para auditoria e reconciliação. Definir retenção e conteúdo mínimo sem duplicar dados sensíveis desnecessariamente.

**Acompanhamento:** issue #308 — OPS-AGT-01, paginação por grupos de requestID, limite por execução, prevenção de starvation e concorrência entre instâncias.

**Estado:** revisão estática documentada. Não foram executados testes, feitas chamadas reais à AGT, consultados dados de produção nem alterado código ou estados fiscais.


### OPS-AGT-02 — criação e extensão de séries AGT: intenção durável e reconciliação (02/01/2027)

Revisão estática de `AgtSerieService`, `AgtClient`, `AgtSerieTest`, `SolicitarSerieAgtCommand`, `Serie`, migrations de séries e `NumeracaoService`.

**Controlos confirmados:**
- A resposta é validada quanto ao código e intervalo antes de gravar a série.
- A série local é única por empresa/código AGT; o serviço rejeita reutilização do mesmo código com tipo, ano, estabelecimento ou contingência divergentes.
- A extensão conserva `ultimo_numero` e usa o maior `ultimo_numero_autorizado` entre o limite já guardado e o devolvido.
- `NumeracaoService` bloqueia a linha da série durante a emissão e impede ultrapassar o limite autorizado; triggers MySQL/SQLite impedem retrocesso do número e eliminação de série já utilizada.
- Os testes existentes cobrem pedido assinado, intervalo autorizado, limite de numeração, extensão sem reinício e código AGT reutilizado com identidade divergente.

**Lacuna P1:**
- `AgtSerieService::solicitar()` gera novo `submissionUUID` em cada chamada, envia o pedido externo e só depois persiste a resposta em `series`. Não existe intenção persistente prévia com UUID/hash/estado nem recuperação do resultado remoto caso a resposta se perca ou a gravação local falhe. Repetir o comando pode emitir novo pedido externo.
- A constraint única local `(empresa_id, agt_codigo)` não resolve a idempotência da chamada externa nem recupera uma autorização cujo resultado não ficou registado localmente.
- Não foi encontrada protecção de concorrência antes da chamada HTTP para duas solicitações simultâneas da mesma identidade de série. O lock em `guardar()` protege a gravação local, não impede dois pedidos remotos.

**Ponto que exige confirmação normativa/técnica:** o código grava `quantidade_autorizada` a partir de `authorizedQuantity` e actualiza o limite final com `max()`. Antes de alterar esta semântica, confirmar na documentação/homologação se a quantidade devolvida na extensão é total ou incremental. Não inferir o significado apenas pelo nome do campo.

**Acompanhamento:** issue #309 — OPS-AGT-02, intenção persistente, retry/reconciliação, serialização por identidade e testes de falha entre AGT e BD local.

**Estado:** revisão estática. Não foram feitas chamadas reais à AGT, executados testes, confirmadas duplicações em produção ou alterados números/séries fiscais.
