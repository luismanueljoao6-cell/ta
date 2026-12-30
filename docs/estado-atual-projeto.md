# Estado atual do projeto — auditoria de documentação

**Data de reconciliação:** 30/12/2026  
**Branch de referência:** main  
**Última integração confirmada nesta revisão:** PR #281, squash commit 6e65326a3cc4e71678517552e2bd03aee034c88e.

Este documento separa código integrado, testes automatizados, validação em ambiente real e certificação/regulação externa. Uma issue só deve ser fechada quando os seus critérios estiverem satisfeitos ou quando o âmbito tiver sido formalmente substituído.

## Resumo executivo

- A PR #281 está integrada. CSP com nonce por resposta, isolamento de política por módulo, endpoint de relatórios e testes E2E estão no código. CI e auditorias de dependências associados à PR passaram.
- Não existe ainda staging HTTPS. A observação de relatórios CSP e a validação operacional representativa continuam pendentes. Os módulos fora do Core devem permanecer em Report-Only até validação própria.
- A issue #283 (advisories de dependências) está tecnicamente resolvida no estado integrado: composer.lock fixa league/commonmark 2.12.0 e nesbot/carbon 3.17.0; os jobs composer-audit e npm-audit da execução #52702025004 passaram. A issue deve ser fechada como concluída, registando a evidência.
- O catálogo central de capacidades e a matriz Gestor/Operador avançaram através das PRs #257–#263. A issue #67 não deve ser fechada automaticamente: é necessário confirmar os critérios de delegação individual, gestão completa por utilizador e proteções administrativas.
- A auditoria multiempresa do Activitylog da issue #84 foi integrada pela PR #124. A issue pode ser fechada quanto ao âmbito técnico implementado; interface de consulta continua fora do âmbito e deve ser tratada como requisito separado se for pretendida.
- O ciclo operacional do Armazém (#100), a conformidade/homologação AGT (#247), reporte bimestral (#79), proteção da branch (#69) e os riscos residuais de jobs/storage (#85) continuam a exigir trabalho ou confirmação.
- Não há evidência de implantação, backup restaurado, entrega real de e-mail, ProxyPay real ou homologação/certificação AGT. Não declarar produção pronta.

## Evidência de CI da PR #281

Execução [#52702025034](https://github.com/luismanueljoao6-cell/ta/actions/runs/52702025034):
- qualidade: sucesso; incluiu npm ci, build Vite, composer validate, Pint, testes PHP e auditoria de subscrições SQLite.
- testes-mysql: sucesso; incluiu suite MySQL, concorrência real e auditoria de subscrições MySQL.
- e2e-csp: sucesso; incluiu Playwright/Chromium e testes de browser CSP.

Execução [#52702025004](https://github.com/luismanueljoao6-cell/ta/actions/runs/52702025004):
- composer-audit: sucesso (composer audit --locked).
- npm-audit: sucesso (npm audit).

Versões confirmadas em composer.lock na main: league/commonmark 2.12.0 e nesbot/carbon 3.17.0.
Os workflows são evidência dos ambientes CI, não de staging/produção.

## Estado por área

| Área | Estado | Trabalho restante / limite |
|---|---|---|
| Core / CSP | Implementado e CI validado | Staging HTTPS, observação/classificação de relatórios e promoção gradual por módulo |
| 2FA e sessões | Reposição administrativa, sessões e rotação de chave integradas em PRs anteriores | Revalidar no ambiente de destino; manter procedimentos de recuperação |
| Permissões | Catálogo e capacidades por módulo avançaram nas PRs #257–#263 | Confirmar concessão/revogação individual, limites de delegação, último Administrador e cobertura de todos os módulos |
| Auditoria multiempresa | PR #124 integrada | UI/endpoint de consulta não faz parte da implementação; qualquer exposição futura requer autorização e desenho próprio |
| Tenancy em jobs/storage | Correções de contexto integradas em PRs anteriores | Rever jobs/listeners/comandos restantes, storage privado, retries/idempotência e worker persistente |
| Faturação / AGT | Núcleo implementado com bloqueios de segurança fiscal | Fechar alocações, FA/RC/AR/RG e SAF-T Payments com especificação/homologação; certificação externa |
| Armazém | Base operacional existente | Divergências, método de valorização, armazém por documento, devoluções e relatórios |
| Subscrições | Ciclo base, confirmação idempotente e inbox/reprocessamento de webhooks implementados | Homologar ProxyPay; pagamentos parciais, excedentes, reembolsos/chargebacks e reconciliação independente com o fornecedor não estão implementados; definir política financeira e testar liquidações reais |
| Atelier | Módulo implementado | Rever riscos residuais de jobs, entrega assíncrona, integrações e fluxo fiscal |
| Estúdio de Música | Módulo implementado | Validar integrações, áudio/ffmpeg, interfaces e fluxos fiscais |
| Produção | Guia de aceitação documentado | Infraestrutura, HTTPS, backups restauráveis, filas, scheduler, monitorização, e-mail e integrações |
| Branch main | **Sem proteção activa confirmada em 30/12/2026** (`protected: false`, `protection.enabled: false`; rulesets vazios) | Exigir PR, bloquear force-push/eliminação e definir checks obrigatórios após rever o impacto no fluxo do mantenedor |

## Issues reconciliadas

### #283 — advisories de dependências
**Estado recomendado: fechar como concluída.** As versões corrigidas estão no lockfile da main e os dois jobs de auditoria da execução #52702025004 passaram. Não manter a descrição antiga que dizia que a PR #281 devia ficar em Draft: a PR #281 foi integrada e a auditoria passou.

### #86 — CSP, 2FA e sessões
**Estado: manter aberta apenas para validação operacional residual.** A descrição histórica sobre migração de views e scripts inline está desactualizada após a PR #281. Reposição administrativa de 2FA, gestão de sessões e suporte de rotação da APP_KEY já foram integrados em PRs anteriores. CSP com nonce, isolamento por módulo, testes Feature/E2E e relatórios foram integrados na PR #281. Falta staging HTTPS e validação real; não activar Enforce globalmente.

### #67 — matriz e interface de permissões
**Estado: parcialmente implementada; manter aberta.** As PRs #257–#263 implementaram fases relevantes: permissões da Faturação, restrições do Operador no Armazém, integridade das concessões, catálogo central, registo de capacidades dos módulos, consulta de capacidades efectivas e papéis operacionais de Atelier/Estúdio. Não afirmar que todos os critérios da issue estão fechados sem confirmar concessão/revogação individual completa, política de delegação e protecções contra autoelevação/remoção do último Administrador.

### #84 — auditoria multiempresa
**Estado: implementação principal integrada pela PR #124; fechar a issue original como concluída quanto ao âmbito descrito.** O contrato, modelo tenant-aware, classificação de eventos, filtragem de dados sensíveis, isolamento fail-closed e testes foram integrados. A UI de consulta não foi criada e permanece fora do âmbito; abrir requisito separado apenas se aprovado.

### #85 — jobs com contexto de empresa e storage
**Estado: manter aberta.** PRs antigas corrigiram vários jobs e listeners, mas a issue mantém trabalho sobre storage privado, revisão de bypasses restantes, workers persistentes e fiabilidade/idempotência de notificações. Revalidar cada ponto na main antes de fechar.

### #69 — proteção da main
**Estado: desprotegida na consulta actual de 30/12/2026; manter aberta.** A leitura `GET /repos/luismanueljoao6-cell/ta/branches/main` devolveu `protected: false`, `protection.enabled: false` e `required_status_checks.enforcement_level: off`; `GET /repos/luismanueljoao6-cell/ta/rulesets` devolveu lista vazia. Isto confirma que não há proteção activa visível nesta consulta. Nenhuma regra foi alterada. Configurar proteção exige decisão administrativa sobre PR obrigatória, bloqueio de force-push/eliminação, checks obrigatórios e compatibilidade com o fluxo do único mantenedor.

### #100 — ciclo operacional do Armazém
**Estado: pendente de decisões e implementação.** Permanecem divergências, valorização, seleção de armazém em compras/vendas, devoluções e relatórios. Não escolher método contabilístico sem decisão funcional.

### #247 — alocações fiscais e comunicação AGT
**Estado: bloqueado por esclarecimento/homologação externa e trabalho técnico.** Manter bloqueios RC/FA/Payments enquanto não houver contrato oficial aplicável, alocações imutáveis completas, validação XSD e ensaios HML. Não declarar conformidade AGT.

### #79 — reporte bimestral / regra dos 60 dias
**Estado: bloqueado por clarificação operacional AGT.** Não inferir comunicação bem-sucedida a partir da idade de uma submissão pendente. Exigir especificação do evento de sucesso, reporte e comprovativo.

## Limites financeiros das Subscrições (auditoria de 30/12/2026)

A revisão do código em `main` confirmou que a confirmação exige correspondência
exacta do montante. Valores inferiores e superiores são rejeitados; não existe
acumulação parcial nem crédito automático de excedentes. O webhook divergente
fica rejeitado para revisão manual. O cancelamento ProxyPay usa
`DELETE /references/{id}` e não é um reembolso de fundos liquidados.

Não foi encontrado fluxo próprio de reembolso, estorno, chargeback ou reversão,
nem consulta independente do estado do fornecedor para localizar pagamentos
sem webhook. A reconciliação actual trabalha com a inbox local, repete
cancelamentos pendentes e lista anomalias. A interface de gateway não normaliza
consulta, reembolso ou estorno. Estes limites estão detalhados em
`Modules/Subscricoes/README.md`. A confirmação final depende de validar os
mecanismos efectivamente disponíveis na conta ProxyPay e de definir a política
financeira/contabilística; a inspecção estática não substitui ensaio real.

## Integridade fiscal das subscrições (auditoria de 30/12/2026)

O fluxo de confirmação de pagamentos activa/estende a subscrição, mas não
chama o `FaturacaoGateway` nem cria/associa documento fiscal. O modelo
`pagamentos` não contém ligação a factura/recibo nem chave fiscal de
idempotência. O contrato actual de Faturação emite recibos para uma empresa
emissora e cliente do mesmo tenant; não representa ainda a operadora SaaS
como emissora e a empresa subscritora como compradora.

Consequentemente, a aplicação não garante que cada pagamento confirmado tenha
exactamente um documento fiscal, nem permite contar os casos reais sem consulta
a dados de produção. A futura integração deve usar identidade fiscal própria
da operadora, outbox/job idempotente, ligação única pagamento-documento e
reconciliação de falhas/duplicações, sem deslocar regras fiscais para
Subscrições. O desenho e os critérios estão em `Modules/Subscricoes/README.md`.
A escolha do documento e o momento fiscal carecem de validação contabilística
e AGT; não se declara homologação.

## Critérios para declarar o projecto concluído

1. Código e documentação reconciliados; issues antigas fechadas ou actualizadas com evidência.
2. Suites PHP/SQLite, MySQL, concorrência, auditorias de dependências e E2E aprovadas no HEAD de integração.
3. Auditoria final de rotas, policies, jobs, listeners, comandos, tenancy e storage em todos os módulos.
4. Fluxos fiscais e SAF-T concluídos segundo documentação oficial e homologação AGT; certificação aplicável obtida.
5. Staging HTTPS exercitado, relatórios CSP classificados e políticas promovidas apenas com evidência.
6. Integrações externas testadas com sandbox/credenciais próprias.
7. Infraestrutura de produção, backups restaurados, workers/scheduler, monitorização, rollback e aceitação operacional comprovados.

## Regra de manutenção desta documentação

Actualizar esta matriz sempre que uma PR for integrada ou uma decisão externa for recebida. Cada item marcado como concluído deve apontar para commit, PR, execução CI, teste ou evidência externa verificável. Não usar implementado, testado, homologado e certificado como sinónimos.

## Integridade do preço, período e renovações (auditoria de 30/12/2026)

A compra inicial copia para a subscrição o preço, a moeda, o período, os limites e os serviços do plano. O pagamento guarda o valor/moeda no momento da criação. Os testes existentes verificam que a alteração posterior do preço do plano não altera o pagamento já gerado e que a alteração de 30 para 60 dias no plano não altera os 30 dias contratados na compra já iniciada.

A confirmação usa o período guardado na subscrição e soma os dias à data de expiração futura quando a empresa ainda está activa; caso contrário, inicia o período em `now()`. A confirmação repetida do mesmo pagamento não estende o prazo uma segunda vez. A política de renovação é configurável: `contratado` mantém o preço original (default), `atual` usa o preço corrente do plano. A opção `atual` exige comunicação prévia, mas não foi encontrada evidência persistida de versão contratual/aceitação pelo cliente.

**Gaps remanescentes:** não existe histórico append-only de versões contratuais e alterações; o modelo comercial de módulos escolhidos livremente ainda não tem tarifário por módulo, prorrata, datas efectivas, acertos ou consentimento; não foi encontrada mudança de plano completa com cotação e vigência; e a correspondência entre valor local e cobrança/liquidação real ProxyPay carece de ensaio com credenciais reais. A subscrição guarda um snapshot actual, não um histórico auditável de todos os termos anteriores.

**Conclusão:** o caminho actual de compra iniciada protege valor e duração contra alteração posterior do plano. A lacuna principal é comercial/contratual e de integração real, não uma falha demonstrada no congelamento da compra. Não foram feitas alterações funcionais nesta revisão. O modelo de módulos livremente combináveis deve ser implementado como contrato modular versionado, sem sobrescrever silenciosamente os termos de períodos já pagos.


## Gestão livre de módulos e divergência com pacotes (auditoria de 30/12/2026)

A revisão cruzada confirmou que o Core permite ao Administrador activar/desactivar módulos livremente, preservando dados e incluindo dependências. Porém, Subscrições continua baseada em quatro pacotes fixos do seeder e o pedido de compra envia apenas `plano_id`. O teste de pacote menor confirma que pagar Faturação desactiva Atelier/Estúdio que estejam activos fora do pacote. A página promete mudança de plano “a qualquer momento”, mas não há cotação modular, consentimento, prorrata, data efectiva ou acerto contratual.

Na confirmação, `PagamentoService` reaplica os serviços do snapshot da subscrição (ou do plano legado) através de `Empresa::definirServicos()`. Uma alteração manual feita pelo Administrador depois de o pagamento pendente ser criado pode, portanto, ser revertida quando esse pagamento for confirmado. A mesma situação é possível na renovação. A confirmação encerra subscrições activas anteriores, mas isso não protege as alterações recentes aos módulos. A tabela operacional `empresa_servicos` não constitui histórico comercial versionado.

**Requisito P1:** separar permissões/acesso aos módulos dos termos pagos. Versionar o contrato (módulos, dependências, preço, moeda, ciclo, limites, vigência, aceitação e actor); ligar cada pagamento à versão exacta; não sobrescrever a lista actual de módulos com um snapshot antigo. Decidir previamente cobrança imediata/prorrata, próxima renovação ou período experimental, bem como remoção, crédito/reembolso e efeitos das dependências. Não implementar tarifário modular nem alterar confirmação fiscal/financeira antes destas regras. Nenhum código funcional foi alterado nesta auditoria.


## Ciclo de vida de módulos: autorização, permissões e tarefas (auditoria de 30/12/2026)

**Comportamentos confirmados:** `Empresa::definirServicos()` desactiva adesões sem apagar os registos; `Servico::comDependencias()` inclui Faturação ao activar Atelier ou Estúdio. O Core provisiona papéis/permissões apenas para serviços activos e fá-lo no registo, na activação e pelo comando de reparação. A documentação do Atelier indica que o provisionamento é aditivo e preserva permissões personalizadas. Assim, desactivar um serviço não equivale a revogar/eliminar os papéis e permissões já provisionados; a protecção depende do middleware de serviço nas rotas.

**Rotas protegidas:** Atelier e Estúdio usam `servico:atelier` e `servico:estudio` no grupo autenticado, além de permissões. As páginas públicas institucionais usam `servico.empresa`. O middleware de serviço falha fechado para serviço desconhecido ou não aderido. A reactivação volta a provisionar permissões sem apagar dados, mas a revisão estática não demonstra todos os cenários de atribuição/revogação personalizada.

**Lacunas P1 encontradas:**
- O Armazém não é um caso do enum `Servico`; o provider declara-o como dependente de Faturação e associa o seu provisionador a `faturacao`, mas `Modules/Armazem/routes/web.php` não aplica `servico:faturacao` nem outro middleware de serviço. As rotas dependem de autenticação, tenant, subscrição e permissões. Como as permissões provisionadas permanecem após desactivar Faturação, existe uma divergência entre a intenção documentada de o Armazém acompanhar Faturação e a protecção efectiva das rotas. Não alterar sem decidir se Armazém é módulo autónomo ou componente incluído em Faturação; depois, alinhar middleware, menu, catálogo e testes.
- O portal por token do Estúdio usa `portal.cliente` e valida token/expiração, mas o middleware `VerificarTokenPortalCliente` não verifica `Empresa::temServico('estudio')` nem `temAcesso()`. Ao contrário da landing pública e do portal do Atelier, o acesso por token pode continuar após desactivação do Estúdio ou perda de acesso da subscrição. É necessária decisão explícita sobre se links de cliente sobrevivem à desactivação/cancelamento; se não, validar serviço e acesso no middleware antes de servir, comentar, aprovar ou descarregar.

**Tarefas em segundo plano:** jobs inspeccionados do Atelier — lembretes de prova, aniversários e campanhas — verificam acesso/subscrição e serviço antes de executar a operação final, incluindo revalidação no job de envio. O scheduler continua a despachar os jobs globais, mas estes devem sair sem executar para empresas sem o serviço. Esta conclusão é limitada aos jobs inspeccionados; falta inventário completo e equivalente de todos os jobs, listeners, comandos e tarefas agendadas do Estúdio, Armazém e Faturação, incluindo tarefas já enfileiradas no momento da desactivação.

**Permissões e dados:** os dados de módulos desactivados são preservados; não foi encontrada eliminação automática. As permissões provisionadas podem permanecer armazenadas, pelo que a segurança não pode depender apenas da ausência do menu ou da permissão. Todas as rotas, APIs, downloads, portais e jobs devem validar o serviço activo no momento de utilização. A auditoria é estática e não substitui testes HTTP de acesso negado, reactivação, token de portal, downloads e jobs pendentes. Nenhum código funcional foi alterado nesta revisão.


## Rotas, portais, downloads e filas após desactivação (auditoria de 30/12/2026)

A revisão das rotas e controladores confirmou:

- **Faturação:** as rotas web e API usam autenticação, tenant, subscrição activa e `servico:faturacao`. O download SAF-T deriva sempre a pasta do `empresa_id` do utilizador, valida o nome do ficheiro e exige metadados de exportação validada. Não foi identificado acesso por ID de outra empresa neste controlador.
- **Atelier:** a área administrativa, incluindo fotografias, está dentro do grupo `servico:atelier`. O portal público assinado está fora do grupo, mas `PortalController::resolverCliente()` valida em cada pedido `Empresa::temAcesso()` e `temServico('atelier')`; portanto, o link não mantém acesso aos dados depois da perda de acesso ou da desactivação do serviço. A rota de cancelamento de marketing é uma excepção intencional: só revoga consentimento e deve continuar a funcionar.
- **Estúdio:** a área administrativa está protegida por `servico:estudio`; o portal por token não está. `VerificarTokenPortalCliente` valida token e expiração, define tenant e limita o cliente aos seus próprios projectos, mas não verifica `temAcesso()` nem `temServico('estudio')`. Os endpoints de reprodução, download, comentário, aprovação e pedido de ajustes podem, assim, continuar acessíveis com token válido depois da desactivação. O download continua a exigir quitação e aceitação dos termos; isso não substitui o controlo de adesão. **Risco P1 confirmado por leitura estática.**
- **Armazém:** todas as rotas web, incluindo exportação CSV, herdam autenticação, tenant e subscrição activa, e usam permissões; não aplicam `servico:faturacao`, apesar de o provider declarar que Armazém acompanha Faturação. A exportação filtra explicitamente saldos, armazéns e produtos por `empresa_id`, o que protege isolamento entre tenants, mas não bloqueia o módulo quando Faturação é desactivada. **Risco P1 confirmado.**

### Jobs e notificações já enfileiradas

Os jobs periódicos de lembretes e campanhas do Atelier revalidam `temAcesso()` e `temServico('atelier')` antes de preparar novos envios; o job de campanha também revalida antes do envio. Os jobs de aniversário, follow-up e lembretes de sessão do Estúdio usam `EmpresasDoEstudio::ativas()`, que filtra serviço Estúdio e acesso. O job de retenção de pedidos/reclamações corre globalmente de propósito e não deve parar quando um tenant desactiva o módulo, pois cumpre retenção de dados. A geração de pré-visualização de áudio já enfileirada não verifica serviço activo; é processamento interno de ficheiro, não exposição directa, mas pode continuar depois da desactivação.

**Lacuna transversal da Outbox:** `ProcessNotificationJob` chama `NotificationProcessor`, que valida a existência/estado da notificação e o tenant, mas não consulta o serviço activo antes de enviar. Assim, notificações já registadas na Outbox (incluindo campanhas, lembretes ou avisos do Estúdio/Atelier) podem ser entregues após a desactivação do módulo. O controlo actual impede a criação de novos envios em vários jobs, mas não cancela nem suspende notificações pendentes já aceites pela Outbox. É necessário decidir se a desactivação deve cancelar, pausar ou deixar concluir envios já enfileirados; qualquer solução deve respeitar mensagens transaccionais/legais e não cancelar o direito de oposição ao marketing. Não há evidência de que uma mensagem já aceite pelo fornecedor possa ser retirada.

### Acções de correcção propostas — ainda sem alteração funcional

1. Aplicar uma verificação de serviço coerente às rotas do Armazém, depois de decidir formalmente se o módulo é incluído em Faturação ou autónomo.
2. Aplicar no middleware do portal do Estúdio uma regra explícita de acesso (serviço activo e política de subscrição) antes de consultar ou servir projectos/áudio, caso a decisão de produto seja revogar links ao desactivar/cancelar.
3. Definir política da Outbox para notificações pendentes por módulo: identificar canal/proprietário do módulo de forma fiável, tratar mensagens pendentes e retries, e preservar comunicações obrigatórias e direitos de oposição.
4. Acrescentar testes HTTP negativos para rotas/exports, portal com token válido após desactivação, e jobs/outbox pendentes; testar também reactivação e preservação dos dados.

A análise é estática do código na `main`; não foram executados testes nem alterado código funcional. O inventário de todos os jobs/listeners de cada módulo ainda não está fechado.


### Complemento — jobs de exportação e notificações directas

A revisão dos workers identificou mais dois casos que exigem uma política de desactivação:

- `GerarSafTJob` recebe uma instância de Empresa e executa pré-validação/geração sem voltar a verificar se Faturação continua activa ou se a subscrição mantém acesso. O dispatch original só ocorre numa rota protegida, mas uma desactivação entre o dispatch e a execução não impede o job de terminar. O ficheiro continua isolado por empresa e só é publicado se passar a validação XSD adoptada. Decidir se operações fiscais já iniciadas devem concluir ou ser canceladas; não confundir com acesso posterior ao download, que volta a passar pelas rotas protegidas.
- O job legado `EnviarMensagemClienteJob` recebe telefone/e-mail/texto sem `empresa_id` nem serviço, e faz retries sem consultar o estado do tenant. É chamado por alguns métodos de `NotificacaoEstudioService`; mensagens já despachadas podem, portanto, continuar ou repetir depois da desactivação. A Outbox também não revalida serviço, conforme acima. Antes de alterar, inventariar usos activos do job legado e migrar para um contexto de notificação que transporte empresa/módulo e aplique a política decidida.

Não foi encontrado provider/job de fila próprio no Armazém durante esta revisão; isso não prova ausência de processamento noutros serviços ou listeners. A conclusão continua limitada aos ficheiros e símbolos inspeccionados.


### Cobertura de testes localizada — ciclo de vida dos serviços

A pesquisa dos testes existentes encontrou cobertura do middleware genérico `ExigirServico` e de rotas não aderidas de Atelier/Estúdio em `Modules/Core/tests/Feature/ServicosAderidosTest.php`. `ServicosPublicosTest.php` cobre a recusa da landing pública do Atelier após remover o serviço e a recusa da landing do Estúdio sem adesão. Isto comprova parte da infraestrutura de controlo, mas não cobre as lacunas específicas encontradas: rotas/exportações do Armazém após remover Faturação; portal por token do Estúdio após desactivação; notificações pendentes na Outbox/legacy job; jobs de SAF-T já despachados. Não foi localizada cobertura específica desses cenários nas pesquisas efectuadas. Não se deve interpretar a ausência de resultados de pesquisa como prova absoluta de que não existe teste indirecto.


## Autorização por tenant e permissões persistentes (auditoria de 30/12/2026)

A leitura de `config/permission.php`, `ResolverAutorizacao`, `TenantManager`, `ExigirAcesso` e dos provisionadores confirmou que o Spatie Permission usa Teams com `empresa_id`. Os registos de permissões são globais por nome, mas os papéis e as atribuições aos utilizadores são específicos de cada empresa. O resolver central só aceita permissões catalogadas quando existe contexto de empresa igual ao `empresa_id` do utilizador e a conta está activa; permissões Spatie atribuídas directamente ao utilizador não são aceites. As permissões delegáveis passam ainda pelo teto do papel e pela tabela tenant-scoped `concessoes_permissoes`. Capacidades reservadas continuam exclusivas do Administrador.

O provisionamento de Atelier, Estúdio e Armazém é aditivo e restaura o contexto/equipa anterior em bloco `finally`; os papéis são criados com `empresa_id` explícito. Os testes localizados cobrem isolamento das permissões do Core entre empresas, recusa de permissões directas, ausência de contexto, concessões individuais, limites por papel e preservação de permissões de outros módulos e personalizadas ao reprovisionar o Estúdio. Não foi encontrada evidência de que a desactivação de um serviço remova os papéis/permissões provisionados — comportamento coerente com preservação e reactivação dos dados.

**Implicação de segurança:** o resolver central não consulta por si só se o módulo associado à permissão está activo. A protecção depende de cada rota/API aplicar também o middleware de serviço apropriado. Portanto, permissões antigas nos papéis não devem ser tratadas como prova de adesão; esconder menus ou remover permissões em massa não é uma correcção suficiente. A lacuna já documentada no Armazém mantém-se: as rotas não aplicam middleware de serviço, apesar de o provisionador acompanhar Faturação. A revisão de API deve confirmar, além da permissão e ability do token, a adesão do módulo quando aplicável.

**Riscos e validação ainda pendentes:** não foi localizada cobertura específica que demonstre que todas as rotas e APIs de cada módulo devolvem 403 após desactivação, seguida de reactivação sem perda de permissões personalizadas. A cobertura existente prova isolamento multiempresa e provisionamento aditivo, mas não substitui testes HTTP de ciclo de vida por módulo. Não foi alterado código funcional nem executada suite de testes nesta auditoria estática.


### Verificação complementar — API e abilities de tokens

A API versionada de Faturação (GET /api/v1/faturacao/faturas) aplica explicitamente auth:sanctum, tenant, subscricao.ativa, servico:faturacao, throttle e api.permissao:faturacao.acesso. O Core determina as abilities no momento de emitir o token através de can() e volta a exigir, em cada pedido, tanto a permissão actual como a ability explícita no token. Assim, uma permissão revogada deixa de autorizar mesmo que a ability antiga permaneça no token; a rota de negócio da Faturação também verifica a adesão ao serviço. As rotas de perfil e gestão de tokens do Core são tenant-scoped e não são endpoints de negócio de um módulo contratado. Não foi localizada, nesta pesquisa, API de negócio equivalente para Armazém, Atelier ou Estúdio; a conclusão não substitui inventário exaustivo de rotas registadas em runtime.


## Auditoria de Policies, FormRequests e autorização interna (30/12/2026)

A revisão de amostras representativas confirmou que o Core usa Policies explícitas para Empresa e Convite. EmpresaPolicy exige correspondência entre empresa do utilizador e recurso, além da permissão Core; ConvitePolicy valida tenant, permissão e limita a revogação de convites de Administrador/Gestor pelo Gestor. AtualizarEmpresaRequest e ConvidarUtilizadorRequest delegam autorização nessas Policies.

No Atelier, os FormRequests sensíveis inspeccionados usam Acesso::pode() para exigir a capacidade específica (criar/gerir pedido, prova, equipa e faturação final); as rotas autenticadas também aplicam permission:* e o middleware de serviço Atelier. No Estúdio, alguns FormRequests de criação apenas verificam utilizador autenticado, mas as operações correspondentes estão dentro do grupo de rotas protegido por auth, tenant, subscrição activa, servico:estudio e permissões por operação. A autorização efectiva não depende apenas do FormRequest. Os campos relacionais inspeccionados restringem cliente, produto, sala, engenheiro e utilizador à empresa autenticada.

O modelo ProjetoMusical e SessaoEstudio usa BelongsToTenant; controladores consultam recursos através de modelos tenant-scoped, e o fluxo de recibo verifica também a relação da factura ao projecto/empresa através do serviço fiscal. As Policies de Empresa/Convite e os FormRequests de Atelier/Estúdio não devem ser considerados substitutos dos middleware de serviço nas rotas.

**Limite da cobertura:** a matriz AutorizacaoMatrizTest classifica middleware declarados na rota e mantém baseline das rotas sem permission:/can:, mas não prova por si só a execução de Policies ou authorize() dos FormRequests. A pesquisa não localizou testes dedicados para cada FormRequest do Estúdio nem testes isolados das Policies Empresa/Convite; existem testes de equipa/papéis do Atelier e testes gerais de isolamento/autorização. Não afirmar ausência absoluta de cobertura indirecta. Recomenda-se acrescentar testes HTTP 403/200 por operação crítica, sobretudo para FormRequests de criação/alteração, e manter os testes de tenant cruzado dos recursos. Esta revisão foi estática; não alterou código nem executou testes.


## Auditoria dos serviços de domínio financeiros e fronteira de autorização (30/12/2026)

A revisão estática de `FaturaService`, `ReciboService`, `NotaCreditoDebitoService`, `AbatimentoAdiantamentoService` e da fachada `FaturacaoGatewayService` confirmou que as regras de integridade fiscal não dependem apenas dos controladores:

- A criação de rascunhos de factura valida empresa/cliente e linhas; a emissão relê a factura por `empresa_id`, usa lock transaccional, verifica subscrição/limite, recalcula totais, atribui numeração/hash/assinatura e grava o snapshot na mesma transacção. A emissão repetida de uma factura já emitida é idempotente.
- O serviço de recibos valida valor positivo, meio de pagamento e mapeamento SAF-T; resolve o cliente dentro da empresa indicada; quando há factura de origem, valida empresa, cliente, estado e saldo sob lock. A numeração, assinatura e snapshot são feitos na transacção. Os tipos RC/RG mantêm os bloqueios AGT documentados até existir homologação.
- O serviço de notas valida cliente e factura de origem no tenant indicado, exige factura emitida para crédito, valida correspondência de cliente/linhas e serializa anulação com lock na factura. A emissão fiscal usa caminho próprio com controlo de estado e integridade.
- O abatimento de adiantamento recebe explicitamente `empresaId`, verifica que FA e FT pertencem à mesma empresa/cliente e usa locks ordenados e chave idempotente. A operação é saldo interno, não altera documentos fiscais já emitidos.
- A fachada `FaturacaoGateway` delega nos serviços centrais e não duplica numeração, assinatura, validação fiscal ou regras de saldo.

**Fronteira de autorização:** estes serviços protegem tenant e invariantes de negócio, mas não são uma camada geral de autorização por papel. O gateway não exige por si só `Acesso::pode()` nem uma identidade de actor; a autorização de utilizador é normalmente aplicada nas rotas/controladores/FormRequests dos módulos consumidores. Isto é aceitável para uma API interna se todos os chamadores forem inventariados e protegidos, mas significa que uma chamada interna, comando, job ou futuro endpoint pode invocar operações sem uma decisão de autorização central. Antes de expor o gateway a novos consumidores, definir um contrato explícito de actor/capacidade ou documentar e testar a autoridade de cada chamador. Não se deve inserir autorização HTTP dentro dos serviços fiscais sem considerar os jobs e integrações legítimas.

### Consumidores Atelier e Estúdio

- `PedidoFaturacaoService` bloqueia o Pedido, valida estado/conclusão e associação fiscal de produto/material, cria a factura pelo gateway e grava a relação no Pedido dentro da transacção. O pagamento final volta a validar tenant, factura emitida, associação e saldo; o recibo é emitido pelo gateway. O sinal legado continua bloqueado, evitando recibo sem FA fiscalmente ligada.
- `FaturacaoEstudioService::registrarRecibo()` confirma que a factura pertence ao projecto e à mesma empresa, calcula o saldo pelo gateway e emite recibo central. A assinatura actual do método usa `string|int|null`, alinhada com o contrato monetário do gateway; a antiga observação documental sobre aceitar `float` deve ser reconciliada como potencialmente desactualizada.
- `FaturacaoEstudioService::cobrarSessao()` consulta `fatura_id` antes de criar a factura e depois associa a factura à sessão; o comentário remete a serialização para o lock do controlador de check-out. A garantia de idempotência depende, portanto, desse chamador e não fica integralmente encapsulada no serviço. Deve ser confirmado se existe constraint única adequada e se todos os caminhos (controller, comando, job ou chamada interna) obtêm o mesmo lock. Recomenda-se teste concorrente de duas cobranças da mesma sessão e, se a garantia não estiver no esquema, mover o lock/controlo para o próprio serviço. Não classificar como duplicação demonstrada sem teste concorrente.
- Os fluxos de Estúdio por pacote/sinal permanecem bloqueados onde a FA/regularização não está homologada; não substituir por FT normal. Os testes devem verificar também o tipo documental, não apenas os montantes.

### Conclusão e trabalho pendente

1. Fazer inventário exaustivo dos chamadores do gateway e dos serviços financeiros, incluindo rotas, jobs, comandos, listeners, schedulers e testes; verificar que cada operação tem autorização adequada ao actor.
2. Confirmar constraints de unicidade e concorrência para ligação sessão→factura, projecto→recibo e pedido→recibo, e acrescentar testes concorrentes reais onde a idempotência hoje depende do controlador.
3. Rever documentação fiscal antiga que ainda menciona parâmetros `float` quando a assinatura actual já aceita apenas texto decimal/inteiro.
4. Não alterar a lógica fiscal nem adicionar autorização genérica ao gateway antes de fechar a matriz de chamadores e os requisitos de operações internas.

Esta secção resulta de leitura estática de ficheiros e pesquisas de símbolos na branch de documentação. Não foram executados testes nem alterado código funcional. A cobertura e os chamadores encontrados não constituem ainda inventário exaustivo.


## Auditoria de escritas directas e imutabilidade dos documentos (30/12/2026)

Pesquisa estática de símbolos de criação e consulta no repositório encontrou:

- `Fatura::create()` no serviço central `FaturaService`; a pesquisa exacta não encontrou outro ponto de criação em código de aplicação.
- `Recibo::create()` no `ReciboService`; restantes ocorrências relevantes encontradas são consultas, exportação/validação SAF-T e testes.
- `NotaCreditoDebito::create()` no `NotaCreditoDebitoService`; consultas adicionais aparecem em exportação/validação e testes.
- A pesquisa não encontrou criação directa de `Pagamento` fora de `SubscricaoService` no código de aplicação pesquisado; há factories/fixtures em testes. `CompraPagamento::create()` está encapsulado em `CompraService`.
- A pesquisa de símbolos não substitui análise AST nem garante que não existam aliases, query builder, SQL directo ou métodos dinâmicos; os resultados são evidência de concentração, não prova absoluta de ausência.

### Imutabilidade na base de dados

A migration `2026_03_01_000009_criar_triggers_imutabilidade.php` cria triggers para `faturas`, `notas_credito_debito` e `recibos`. Quando o estado antigo já é o estado final (emitida/emitido), os triggers bloqueiam UPDATE e DELETE ao nível da base de dados. A própria migration explica que a trait Eloquent não intercepta operações em massa; os triggers fecham esse caminho em MySQL e SQLite. Outros drivers não recebem esta segunda camada na migration actual.

Consequências:
- O documento fiscal emitido não pode ser corrigido por update/delete normal nem por update em massa; a correcção tem de seguir o fluxo fiscal próprio (NC/ND ou outro processo autorizado).
- Rascunhos continuam mutáveis até à emissão, conforme o ciclo de vida previsto.
- A protecção por trigger cobre estas três tabelas, não todos os registos auxiliares relacionados (linhas, evidências, anexos, submissões AGT). É necessário confirmar se a integridade dos filhos está protegida por relações, serviços e regras de retenção; não assumir que os triggers dos documentos bloqueiam automaticamente alterações em tabelas auxiliares.

### Pontos que permanecem por verificar

1. Fazer pesquisa orientada por AST/SQL para identificar escritas indirectas em tabelas fiscais e auxiliares, incluindo `DB::table()->update/delete`, `upsert`, `forceFill`, SQL raw e listeners.
2. Confirmar em cada driver suportado que a migration cria triggers equivalentes; hoje a própria migration só implementa MySQL e SQLite.
3. Verificar se as operações administrativas de rejeição/correcção AGT alteram apenas rascunhos ou estados permitidos e não tentam reescrever documentos emitidos.
4. Inventariar constraints e integridade referencial das tabelas filhas e confirmar o comportamento de exclusão/arquivamento.
5. Executar testes de integração em MySQL para UPDATE/DELETE em massa de cada tipo documental e para os fluxos legítimos de emissão/correcção. A leitura estática desta etapa não executou testes.

Nenhum código funcional foi alterado nesta etapa.


### Verificação complementar — linhas fiscais, séries e relações de empresa

A migration `2026_10_09_000010_endurecer_imutabilidade_linhas_series_e_fks.php` acrescenta uma segunda camada que não tinha ficado descrita na primeira passagem:

- `fatura_linhas`: triggers impedem INSERT, UPDATE e DELETE quando a factura pai está emitida.
- `notas_credito_debito_linhas`: a mesma protecção quando a nota pai está emitida.
- `series`: triggers impedem retrocesso de `ultimo_numero` e eliminação de uma série já utilizada.
- Em MySQL, a migration substitui FKs `empresa_id` com `ON DELETE CASCADE` por `RESTRICT` nas tabelas `faturas`, `series`, `notas_credito_debito` e `recibos`, para evitar que apagar uma empresa elimine documentos fiscais/numeração.
- Os triggers de linhas e séries são implementados para MySQL e SQLite; a troca de FKs para RESTRICT só é executada em MySQL. Outros drivers não recebem estas protecções nesta migration.

A classe `ImutabilidadeLinhasTest` contém testes para alterar/apagar/adicionar linhas de factura emitida, alterar linhas e cabeçalho de nota emitida e impedir retrocesso de série. O teste verifica explicitamente a presença do trigger SQLite de linhas de notas. Esta evidência é de código de teste existente, não de execução nesta auditoria.

A pesquisa de `DB::table('faturas')`, `recibos` e `notas_credito_debito` encontrou no código de aplicação uma leitura na validação de alteração do NIF e leituras na conta corrente; as escritas SQL directas encontradas nos resultados são sobretudo testes que simulam corrupção/legado. Não foi identificado, nesta pesquisa, um caminho de aplicação que actualize directamente os cabeçalhos emitidos.

**Limite importante:** não foram identificados triggers equivalentes para todas as tabelas auxiliares possíveis (por exemplo, evidências do adquirente, submissões AGT, anexos ou pivots de ligação). A revisão dessas tabelas e respectivas FKs permanece necessária. Também falta confirmar as migrations em cada driver efectivamente suportado e executar o grupo de testes em MySQL.



## Auditoria complementar — evidências do adquirente e submissões AGT (30/12/2026)

### Evidências associadas às notas de crédito

A migration `2026_12_03_000002_create_nota_credito_evidencias_adquirente.php` cria a tabela `nota_credito_evidencias_adquirente` com `empresa_id`, referência à nota, tipo de evento, dados do adquirente, observação e metadados do ficheiro. A FK para `empresas` usa `RESTRICT`; a FK para `notas_credito_debito` também usa `RESTRICT`. Índices apoiam a consulta por empresa/nota/data e por nota/tipo/data.

O serviço `NotaCreditoEvidenciaAdquirenteService` só aceita eventos numa nota de crédito emitida, valida a aplicabilidade da resposta V/N/R e cria um novo registo; não actualiza eventos anteriores. Quando existe anexo, guarda-o no disco privado `local`, sob caminho segmentado por empresa e nota, com nome UUID, e persiste nome original limitado, MIME detectado, tamanho e SHA-256. Se a transacção falhar, tenta apagar o ficheiro que acabou de guardar. O controlador limita o upload a PDF/JPG/JPEG/PNG e 10 MB; o download exige a mesma empresa e a mesma nota, confirma que o ficheiro existe e responde com `private, no-store` e `nosniff`.

A migration cria triggers append-only que bloqueiam UPDATE e DELETE em MySQL e SQLite. Esta é uma protecção real ao nível da BD, para além da convenção do serviço. O modelo usa `BelongsToTenant`, mas a tabela não tem FK composta que imponha que o `empresa_id` da evidência corresponda ao `empresa_id` da nota referenciada. O serviço normal deriva ambos da nota e o download volta a verificar a correspondência, mas uma escrita directa na BD ou um chamador interno incorrecto ainda pode tentar gravar uma combinação inconsistente. Recomenda-se avaliar constraint composta (com índice/unique correspondente na tabela pai) ou trigger de validação em ambos os drivers suportados. Não é evidência de exploração por HTTP no fluxo inspeccionado.

O campo `registado_por` é unsigned bigint nullable, sem FK declarada para `users`; isto preserva o histórico mesmo que um utilizador seja removido, mas deixa a integridade do actor dependente da aplicação. A retenção e o acesso administrativo a evidências devem ser definidos como parte da política fiscal/documental. A pesquisa não localizou teste dedicado e completo que prove isolamento cruzado, download privado, limpeza de ficheiro em falha e bloqueio append-only em ambos os drivers; há referências de uso em `NotasInterfaceTest`, mas não foi executada suite nesta auditoria.

### Submissões à AGT

A tabela `agt_submissoes` separa o estado da comunicação AGT dos documentos emitidos, que permanecem imutáveis. Guarda empresa, tipo/ID/número documental, estado, UUID de submissão, request ID, tentativas, erros e timestamps. Existe unicidade em `(documento_type, documento_id)`, impedindo mais de uma submissão por identidade polimórfica de documento, e índice por empresa/estado. As migrations posteriores acrescentam timestamp original e hash do payload para impedir reutilizar o mesmo UUID com payload diferente.

O modelo `AgtSubmissao` não usa `BelongsToTenant` intencionalmente: a documentação do modelo limita o acesso a comandos/jobs internos que operam entre empresas e afirma que não é exposto directamente em pedidos HTTP. O serviço de submissão filtra por empresa ao resolver o documento e agrupa operações por empresa/request ID; reenvios usam transacção e lock. A revisão deve preservar esta fronteira: não expor IDs de submissão em endpoints tenant sem resolver autorização e ownership explicitamente.

**Diferença de integridade entre drivers:** a migration inicial cria FK `agt_submissoes.empresa_id` com `cascadeOnDelete()`. A migration `2026_11_10_000025_integridade_abatimentos_e_fks_fiscais.php` troca CASCADE por RESTRICT apenas no ramo MySQL. No ramo SQLite, cria triggers de abatimentos mas não altera a FK de `agt_submissoes`; portanto, a relação mantém o comportamento CASCADE nesse driver. O script `scripts/verificar-migracoes.sh` confirma explicitamente RESTRICT em MySQL, incluindo `agt_submissoes`, mas não resolve a divergência SQLite. Se SQLite for driver de teste suportado, a suite não representa a política de retenção MySQL nesta relação; se for apenas driver de teste, documentar essa diferença e acrescentar teste MySQL para a retenção. Não afirmar paridade entre drivers.

A submissão AGT usa relação polimórfica sem FK directa para cada tabela documental. A unicidade e o serviço protegem o fluxo normal, mas a BD não consegue impedir sozinha uma submissão com `empresa_id` diferente da empresa do documento. A resolução do documento no serviço filtra empresa, mas recomenda-se teste negativo de tenant cruzado e validação de integridade/reconciliação para registos órfãos ou inconsistentes. A pesquisa não encontrou teste dedicado de submissões com documento de outra empresa; os testes de concorrência e submissão localizados cobrem outros cenários. Esta observação é uma lacuna de defesa em profundidade, não um incidente confirmado.

### Decisões e validações pendentes

1. Decidir se SQLite é driver de teste oficialmente suportado e, em caso afirmativo, alinhar ou documentar explicitamente a política de retenção de `agt_submissoes` face ao MySQL.
2. Avaliar integridade composta `empresa_id + nota/documento` para evidências e submissões, sem introduzir FKs incompatíveis com o desenho polimórfico actual.
3. Acrescentar testes negativos de associação entre empresas, acesso/download de evidências, append-only e tentativa de exclusão de empresa com histórico AGT.
4. Definir retenção legal, arquivo e procedimento de acesso às evidências e submissões; `RESTRICT` impede exclusão física mas não define por si só prazos ou arquivo.
5. Verificar falhas operacionais do armazenamento privado (disco indisponível, limpeza após rollback, ficheiro órfão) e integridade do hash no processo de recuperação, sem assumir que o hash é revalidado no download.

A análise foi estática na branch de documentação. Não foram executados testes nem alterado código funcional.



## Auditoria complementar — abatimentos, séries e relações entre documentos (30/12/2026)

### Abatimentos de adiantamentos

A migration `2026_11_10_000024_create_adiantamento_abatimentos_table.php` define `empresa_id` com RESTRICT, duas FKs para faturas, chave única `(empresa_id, chave)` e índices por empresa/FA e empresa/FT. A migration seguinte cria triggers que impedem que FA e FT sejam o mesmo documento e verificam que ambas pertencem à empresa indicada. A regra de mesma empresa existe em MySQL e SQLite. UPDATE/DELETE são bloqueados por triggers em ambos os drivers (MySQL na migration inicial; SQLite na migration seguinte).

O serviço `AbatimentoAdiantamentoService` volta a validar tenant, tipo e estado FA/FT, cliente igual, saldo recebido/disponível e saldo da FT, e bloqueia ambas as facturas por ordem de ID dentro da transacção. A chave de idempotência é única por empresa e a reutilização com conteúdo diferente é rejeitada. Existe teste concorrente de recuperação de chave duplicada, mas o próprio teste documenta que simula a corrida e não substitui processos paralelos reais em MySQL. A homologação AGT do abatimento é verificada antes de permitir a operação quando a integração AGT está activa.

**Limite de defesa em profundidade:** as FKs para `faturas` são individuais; a correspondência de empresa é assegurada pelo trigger e pelo serviço, não por FK composta. O trigger valida apenas INSERT, mas UPDATE/DELETE são bloqueados integralmente, pelo que a ausência de trigger de validação de UPDATE não abre um caminho normal de alteração. O teste `IntegridadeMigracoesTest` cobre empresa cruzada, auto-referência, imutabilidade e FK RESTRICT no código de teste. Não foi executado nesta auditoria.

### Séries e documentos

A tabela `series` tem unicidade por empresa, tipo documental, ano e prefixo. A migration de endurecimento cria triggers MySQL/SQLite para impedir retrocesso de `ultimo_numero` e eliminar uma série já utilizada. A FK `empresa_id` das séries é alterada de CASCADE para RESTRICT apenas em MySQL; a alteração não é aplicada em SQLite nessa migration. O teste de retenção fiscal confirma explicitamente RESTRICT em MySQL e é ignorado em SQLite, pelo que não há paridade comprovada para eliminação da empresa entre drivers.

As tabelas `faturas`, `notas_credito_debito` e `recibos` têm FKs individuais para empresa, série, cliente e, quando aplicável, documento de origem. A migration 000010 altera a FK de empresa para RESTRICT em MySQL e mantém a imutabilidade de documentos emitidos por triggers em MySQL/SQLite. Porém, não foi identificada constraint composta que force `serie_id` e `cliente_id` a pertencerem à mesma `empresa_id` do documento. Nas notas e recibos, também não foi identificada FK composta que force a factura de origem a pertencer à mesma empresa/cliente. Os serviços centrais fazem verificações de tenant, cliente e documento de origem nos fluxos inspeccionados, mas a BD isoladamente não expressa todas essas invariantes.

A unicidade `(serie_id, numero_sequencial)` protege contra repetição de número dentro da série, mas não foi localizada constraint única adicional para `numero_documento` por empresa. O formato e a sequência são construídos pelo serviço de emissão; convém confirmar se a unicidade funcional do número documental está coberta em todos os tipos e legados, sem assumir que o índice sequencial cobre divergências de prefixo/representação.

### Relações e retenção

As FKs de `faturas`, `notas_credito_debito`, `recibos` e `series` para `empresas` começam como CASCADE nas migrations iniciais e são convertidas para RESTRICT apenas no ramo MySQL da migration 000010. `adiantamento_abatimentos` já nasce com RESTRICT. A política descrita nas migrations é manter evidência fiscal e encerrar empresas por soft delete, não apagar definitivamente. O script `scripts/verificar-migracoes.sh` verifica as FKs de empresa em MySQL, incluindo abatimentos e submissões AGT.

As relações individuais com série, cliente e factura de origem não têm acção de cascata explícita nas migrations examinadas; o comportamento é o default da FK do driver. Não foi observada uma política única e documentada para remoção/anonimização de clientes com documentos fiscais, nem para clientes com rascunhos. Antes de introduzir purga, anonimização ou retenção automatizada, é necessário definir a política legal e testar as dependências em cada driver.

### Lacunas e próximos testes

1. Testes negativos de inserção directa para documento com série, cliente ou factura de origem de outra empresa, em MySQL e SQLite.
2. Confirmar unicidade de `numero_documento` por empresa/tipo/série e comportamento de documentos legados sem número.
3. Testar exclusão física de empresa com documentos e submissões em MySQL; documentar a diferença SQLite ou implementar equivalência deliberada.
4. Testar remoção de cliente com facturas, notas, recibos e rascunhos, e definir retenção/anonimização.
5. Rever as tabelas de arquivo de chaves e referências AGT restantes para confirmar se têm retenção, tenant e imutabilidade equivalentes.

A revisão foi estática na branch documental. Não foram executados testes nem alterado código funcional.


## Auditoria — chaves de assinatura fiscal, arquivo histórico e rotação (30/12/2026)

### Controlos existentes confirmados no código

- A assinatura documental usa JWS RS256 e exige chave RSA com o tamanho mínimo configurado (por omissão, 2048 bits). Em produção ou com a AGT activa, a resolução da chave privada é feita por NIF em `FATURACAO_CHAVES_DIR/{NIF}.pem`; a chave genérica só é aceite em `local/testing` e com a AGT desligada.
- A chave privada do software, configurada por `FATURACAO_AGT_CHAVE_SOFTWARE`, é distinta e assina o bloco `softwareInfo`. A assinatura de requisição do emissor usa a chave resolvida em `AssinaturaFiscalService`. A distinção técnica existe; o âmbito jurídico/normativo da chave documental continua pendente em H10.
- `faturacao_chaves_publicas` guarda PEM público e fingerprint SHA-256 por `empresa_id + versao`, com unicidade nessa combinação. A chave privada não é persistida na tabela. O serviço valida o fingerprint ao resolver o arquivo e recusa reutilizar uma versão com outra chave.
- FT, NC/ND e recibos persistem `chave_versao` no documento. Na emissão, o serviço arquiva a chave pública derivada da chave privada efectivamente carregada, evitando reler o ficheiro após uma rotação concorrente.
- `AgtDocumentoBuilder` e `SafTPreValidacao` procuram a chave pública histórica exacta por empresa/versão e bloqueiam o envio ou a pré-validação quando o arquivo não existe ou não é íntegro.
- `faturacao:verificar-chaves` verifica chaves empresariais, tamanho/tipo RSA, reutilização entre empresas, chave genérica e arquivo histórico; alerta para permissões abertas nas chaves empresariais. O documento operacional recomenda ficheiros 0600, backups cifrados e separados da base de dados, execução antes de deploy/restauro/rotação e confirmação HML.
- Os testes localizados cobrem JWS válido/adulterado, payload alterado, chave errada, arquivo por versão, recusa de reutilização, rotação preservando a chave pública anterior e isolamento entre empresas. A pesquisa também localizou testes de pré-validação que bloqueiam documentos sem arquivo histórico. Não foram executados nesta auditoria.

### Lacunas e riscos identificados

1. **P2 — comando de auditoria da cadeia não respeita a versão histórica de cada documento.** `VerificarCadeiaFiscalCommand` escolhe a chave pública actual derivada da chave privada instalada (ou uma chave pública manual/global) por empresa e usa-a para todos os documentos. Não consulta `chave_versao` nem `chavePublicaDaVersao(empresa_id, chave_versao)`. Depois de uma rotação legítima, documentos antigos assinados com a versão anterior podem ser reportados como assinatura inválida, apesar de a chave pública histórica estar arquivada. O comentário do próprio comando diz que documentos antigos precisam da chave histórica, mas a implementação não a resolve automaticamente. A pré-validação SAF-T e o builder AGT já fazem essa resolução correcta. Corrigir o comando e acrescentar teste de auditoria com dois documentos da mesma empresa, assinados com versões 1 e 2, sem passar uma chave manual.
2. **P2 — verificação de permissões incompleta para a chave do software.** O comando analisa validade e tamanho RSA da chave do software, mas não aplica a mesma verificação de permissões do ficheiro que aplica às chaves das empresas. A documentação exige 0600 para os ficheiros privados. Acrescentar validação equivalente e teste específico para a chave do software, sem imprimir conteúdo ou caminhos sensíveis nos erros destinados ao utilizador.
3. **P2 — protecção operacional depende de disciplina de deploy.** O código não cifra as chaves privadas em repouso nem implementa KMS/HSM; lê PEM do sistema de ficheiros. O controlo descrito é permissões do sistema operativo e backups cifrados, mas a aplicação não verifica que os backups estão cifrados, separados, restauráveis ou sujeitos a controlo de acesso. A perda/compromisso da chave privada exige procedimento operacional e confirmação AGT. Não há evidência nesta auditoria de KMS/HSM, rotação automática ou teste de recuperação de backup.
4. **P2 — arquivo histórico sem FK para empresa e sem política de retenção explícita.** A migration cria `empresa_id` e índices, mas não declara FK para `empresas`; a unicidade protege empresa/versão e o serviço valida o uso normal. Não foi localizada política explícita de retenção, exportação/backup/restauro nem controlo de integridade operacional do arquivo histórico. A tabela é crítica para verificar documentos antigos e deve acompanhar a retenção fiscal.
5. **P1 operacional — documentos anteriores à criação do arquivo histórico podem ficar sem validação.** A documentação do módulo reconhece que documentos emitidos antes da migration podem não ter chave pública histórica e não devem ser preenchidos automaticamente com a chave actualmente instalada. O comando de verificação identifica ausência de versão/arquivo e o SAF-T/AGT bloqueiam quando não conseguem validar. É necessário inventariar esses documentos por empresa/versão e recuperar a chave pública original a partir de fonte fiável antes de qualquer tentativa de migração/arquivo; nunca associar a chave actual por suposição.
6. **H10 continua pendente:** confirmar formalmente com a AGT se a chave documental pertence à empresa emitente ou ao produtor do software, o provisionamento, comunicação, versão e revogação. A separação implementada no código não resolve a interpretação normativa.

### Acções recomendadas

- Corrigir `VerificarCadeiaFiscalCommand` para verificar cada documento com a chave pública arquivada da sua empresa e `chave_versao`; manter a opção manual apenas como override explícito, com semântica documentada e sem ocultar versões diferentes.
- Aplicar verificação de permissões à chave privada do software e incluir teste.
- Criar inventário de documentos sem `chave_versao`/arquivo histórico antes de produção e procedimento auditável de recuperação da chave pública original.
- Definir runbook de cofre, backups cifrados, separação de acessos, teste periódico de restauro, rotação, revogação e resposta a fuga/perda; avaliar KMS/HSM antes de produção real.
- Manter a confirmação AGT H10 como bloqueio de homologação, sem declarar conformidade apenas porque JWS local e SAF-T passam na validação interna.

A revisão foi estática na branch documental. Não foram alterados ficheiros funcionais nem executados testes.


## Auditoria — segredos, APP_KEY, credenciais externas e recuperação (30/12/2026)

### Controlos confirmados

- `.env`, `.env.backup`, `.env.production`, `*.pem`, `*.key`, `storage/app/faturacao/` e `storage/keys/` estão no `.gitignore`. O `.env.example` não contém valores reais e identifica-se expressamente como configuração local/testes.
- `config/app.php` usa AES-256-CBC e lê `APP_KEY`; suporta `APP_PREVIOUS_KEYS` para chaves anteriores. O guia de produção exige chave persistente, backup protegido e plano específico de rotação, alertando que valores cifrados dependem dela.
- ProxyPay obtém a API key do ambiente/configuração, usa-a no cabeçalho Authorization e também como segredo HMAC-SHA256 do webhook. Os logs da integração omitem a resposta do fornecedor e não registam a chave. O endpoint exige assinatura de 64 hex e compara com `hash_equals` sobre o corpo HTTP original.
- A configuração de filesystem disponibiliza discos local, public e S3. O disco local aponta para `storage/app/private`; o guia de produção exige persistência, privacidade e backup. O guia CORE-07 adverte que fotos do Atelier usam explicitamente o disco local, não migram automaticamente para S3 e precisam de volume partilhado/persistente em múltiplas instâncias.
- `docs/deploy-producao.md` descreve backup consistente da base de dados, backup dos ficheiros privados/legados, cifra e cópia separada, teste de restauração e backup antes de migrations. O documento é checklist operacional, não mecanismo automático.

### Lacunas / riscos

1. **P1 operacional — recuperação não automatizada nem demonstrada.** Nas pesquisas de código e workflows não foi localizado mecanismo versionado de backup/restauro automatizado, política de retenção, verificação periódica de checksum, monitorização de sucesso/falha ou ensaio de recuperação integral. O guia define o que o operador deve fazer, mas não prova que exista execução agendada nem backup restaurável. Antes de produção, definir responsável, RPO/RTO, frequência, retenção, cifra, cópia off-site, imutabilidade contra ransomware, alertas e ensaios documentados de restauro DB + ficheiros + chaves.
2. **P1 — APP_KEY é ponto único de recuperação para dados cifrados.** A configuração suporta `APP_PREVIOUS_KEYS`, mas não foi localizada automação/teste de rotação, inventário dos dados cifrados, plano de rollback ou ensaio de recuperação após perda/compromisso da chave. Não rodar a chave como operação normal nem gerar uma nova a cada deploy. Fazer backup seguro e testar o processo em ambiente isolado; verificar também sessões, cookies, tokens/segredos cifrados e dados que usem o Crypt Laravel.
3. **P2 — ausência de cofre de segredos integrado demonstrado.** O projeto consome segredos via variáveis de ambiente e caminhos de ficheiro; não foi localizada integração com Vault/KMS/secret manager nem rotação automática. O isolamento real depende do ambiente de deployment e das permissões do host, ainda não existente/validado em staging.
4. **P2 — ProxyPay usa a mesma API key para API e HMAC do webhook.** É coerente com a implementação documentada, mas não há segredo separado para webhook. A rotação exige coordenação com o painel/fornecedor e implantação sincronizada; não foi localizado procedimento de sobreposição de chaves, período de transição ou teste de rotação sem interrupção. Confirmar com ProxyPay se a mesma credencial é obrigatória e qual o processo oficial de renovação/revogação.
5. **P2 — cópia de segurança de chaves fiscais deve acompanhar DB e ficheiros.** O arquivo de chaves públicas está na base de dados; chaves privadas empresariais e do software estão em ficheiros externos. Uma restauração só da DB ou só do volume deixa o sistema inconsistente e pode impedir validação/assinatura. O runbook deve inventariar e restaurar em conjunto DB, storage privado, chaves privadas, configuração/segredos e versão de código, sem colocar chaves privadas no Git ou nos logs.
6. **P2 — armazenamento multi-instância.** O disco S3 existe na configuração genérica, mas as fotos privadas do Atelier usam explicitamente o disco local. A configuração `FILESYSTEM_DISK=s3` não migra esses dados. A arquitectura de volume persistente partilhado ou migração explícita para object storage tem de ser escolhida e testada antes de escalar para várias instâncias.
7. **P2 — configuração de exemplo é insegura por desenho para produção.** `.env.example` usa local/SQLite, `APP_DEBUG=true`, `SESSION_ENCRYPT=false`, mail em log e ProxyPay sandbox. Está claramente rotulado como local/testes e o guia proíbe copiá-lo directamente para produção; o processo de deployment deve impor a checklist e verificar valores efectivos sem revelar segredos.

### Acções recomendadas

- Criar runbook operacional verificável de backup/restauro com RPO/RTO, responsáveis, retenção, cifra, cópia fora do ambiente, alertas e teste periódico de recuperação completa.
- Acrescentar teste controlado de rotação/recuperação de `APP_KEY` com `APP_PREVIOUS_KEYS`, incluindo dados cifrados representativos e rollback; não executar rotação em produção sem plano aprovado.
- Definir armazenamento de segredos por ambiente, controlo de acesso, auditoria e rotação coordenada; avaliar secret manager/KMS sem assumir que já existe.
- Documentar rotação ProxyPay e verificar com fornecedor se API e webhook devem partilhar a mesma chave.
- Garantir backups coerentes de DB, storage, chaves e configuração; restaurar em conjunto num ambiente isolado.
- Decidir armazenamento privado multi-instância para Atelier antes de qualquer escala horizontal.

A revisão foi estática, via GitHub. Não foram encontrados nem executados scripts de backup/restauro nesta auditoria; não foram alterados ficheiros funcionais.

## Auditoria — observabilidade, logs, filas e detecção de falhas (30/12/2026)

### Controlos existentes confirmados

- A aplicação expõe `GET /up`. É uma verificação básica de disponibilidade/arranque; não demonstra por si só saúde funcional de MySQL, cache, workers, gateway, AGT ou storage.
- Core agenda `notifications:recover` a cada minuto, com `withoutOverlapping(10)` e `onOneServer()`. O comando recupera notificações pendentes/retries parados, converte leases abandonados em `unknown_result` sem reenvio automático e emite avisos de log para leases abandonados, dead letters recentes e resultados desconhecidos há mais de uma hora.
- A Outbox guarda tentativas e estados detalhados, incluindo accepted, delivered, read, failed, dead_letter e unknown_result. Dados de destinatário e payload são cifrados no modelo; esses campos e lock_token estão ocultos na serialização.
- `subscricoes:saude` corre de hora a hora, verifica heartbeat da rotina diária, webhooks recebidos/falhados há mais de 15 minutos, webhooks rejeitados/ilegíveis, jobs database com mais de 10 minutos e failed_jobs das últimas 24 horas. Emite código de saída 1 e Log::critical quando detecta problemas.
- `subscricoes:reconciliar` corre de 10 em 10 minutos; a rotina de saúde e a verificação de configuração correm conforme o provider. A sincronização AGT corre de minuto a minuto apenas quando `faturacao.agt.ativo` está ligado e devolve contagens de enviados, rejeitados, erros e pendentes.
- `config/logging.php` disponibiliza canais single, daily, monthly, Slack, Papertrail, stderr, syslog e errorlog. O canal daily suporta retenção configurável por `LOG_DAILY_DAYS` (por omissão 14). A stack por omissão usa single, e o nível por omissão é debug.
- O scheduler agenda limpeza de jobs falhados após 720 horas (30 dias), configurável; não é um sistema de alertas e elimina histórico antigo.

### Lacunas e riscos

1. **P1 operacional — alerta não equivale a notificação entregue.** Os comandos de saúde e Outbox escrevem logs e/ou retornam código de saída de falha, mas não foi localizada integração activa que garanta encaminhamento dos eventos críticos para um destinatário operacional, confirmação de recepção, escalonamento ou alerta se o próprio scheduler/worker parar. O canal Slack existe em configuração, mas a stack por omissão é single; não foi encontrada prova de webhook configurado ou de canal Slack usado pelo código.
2. **P1 — ausência de heartbeat independente do scheduler/worker.** A saúde de Subscrições lê o heartbeat da rotina diária e detecta alguns sintomas de fila parada, mas não prova a execução contínua de todas as tarefas agendadas nem a presença de workers vivos. Se scheduler e worker pararem ao mesmo tempo, o comando horário também deixa de correr e não pode alertar sozinho.
3. **P2 — `/up` é demasiado básico para SLO operacional.** Não foi localizada uma verificação consolidada de dependências críticas com estado separado para DB, cache/locks, storage, fila, ProxyPay e AGT. Não expor diagnóstico detalhado de infraestrutura publicamente.
4. **P2 — observabilidade de filas incompleta.** A verificação de Subscrições mede jobs database atrasados e falhados recentes, mas não foi localizado painel/telemetria agregada para profundidade por fila, idade do job mais antigo, taxa de falha/retry, duração p50/p95, throughput, saturação, memória do worker e jobs presos por módulo. A limpeza de failed_jobs após 30 dias pode apagar evidência se não existir exportação/alerta prévio.
5. **P2 — monitorização AGT não suficientemente independente.** O comando imprime contagens e a documentação pede monitorização, mas não foi localizado alerta persistente específico para submissões rejeitadas, erros repetidos, estados pendentes envelhecidos ou divergência entre estado local e AGT. Definir limiares por antiguidade/estado, não apenas pelo exit code.
6. **P2 — logs locais por omissão e nível debug.** A configuração default é stack→single com nível debug. O canal daily/rotação só é efectivo se escolhido no ambiente. Definir destino centralizado, retenção, rotação, permissões e redacção, sem enviar payloads, contactos, tokens ou chaves.
7. **P2 — ausência de métricas/tracing distribuído demonstrado.** Não foi localizada instrumentação de métricas, tracing distribuído ou correlação ponta a ponta entre pedido HTTP, job, webhook, pagamento, documento fiscal e chamada externa.
8. **P2 — histórico de auditoria não tem retenção operacional definida.** A limpeza de activitylog está deliberadamente fora do scheduler por depender de decisão legal/fiscal. Falta definir retenção, acesso, exportação e capacidade de pesquisa/alerta para eventos administrativos críticos.

### Acções recomendadas

- Configurar monitor externo de `/up`, scheduler heartbeat, worker heartbeat e dependências, com alertas e escalonamento testados.
- Encaminhar logs críticos para serviço centralizado (ou canal Slack/Papertrail/syslog devidamente configurado), com alertas por dead letter, unknown_result, falhas de pagamento, erros AGT e scheduler parado.
- Definir métricas e dashboards: disponibilidade, latência, filas por idade/profundidade, failed jobs, Outbox por estado, webhooks pendentes, pagamentos por reconciliar e submissões AGT por estado/antiguidade.
- Definir política de logs em produção: nível adequado, retenção, rotação, acesso, exportação e mascaramento.
- Criar health checks internos para dependências sem revelar segredos/infraestrutura ao público.
- Antes de reduzir retenção de failed_jobs ou logs, exportar os dados necessários para auditoria e suporte.
- Definir política legal/fiscal de retenção de activitylog e evidência de exportação.

A auditoria foi estática na branch documental. Não foram configurados serviços externos, não foram executados testes nem verificados processos de worker/scheduler em ambiente real.
## Auditoria — desempenho, índices e escalabilidade (30/12/2026)

### Fundamentos existentes

- O multi-tenant aplica filtro de empresa nos modelos/consultas; várias listagens principais usam eager loading (`with`) e paginação (`paginate(20/25)`), reduzindo N+1 óbvio nas listas inspeccionadas.
- Existem índices compostos relevantes: `faturas(empresa_id, estado)`, `recibos(empresa_id, estado)`, `atelier_pedidos(empresa_id, status)` e `(empresa_id, cliente_id)`, `projetos_musicais(empresa_id, estado)`, `sessoes_estudio(empresa_id, estado)` e `(sala_estudio_id, inicio_previsto, fim_previsto)`, saldos/movimentos de stock por empresa e relações, inventários e transferências.
- O relatório/exportação de saldos do Armazém usa `cursor()` e resposta CSV em streaming, evitando carregar todos os resultados na memória. Listagens de movimentos e documentos usam paginação.
- Os serviços de stock e emissão usam transacções e locks para consistência. O serviço de stock do Armazém bloqueia a linha da Empresa para serializar operações da mesma empresa; o comentário assume que os bloqueios poderão ser afinados para produto após testes de carga.
- `config/database.php` suporta MySQL/MariaDB e Redis; `config/cache.php` e `config/queue.php` têm drivers Redis. Os defaults de configuração são cache database e queue database, mas o ambiente pode substituí-los.

### Riscos e oportunidades identificados no código inspeccionado

1. **P1 — bloqueio global por empresa nas operações de stock.** `ArmazemStockService::prepararOperacao()` bloqueia a linha da Empresa antes de validar armazém/produto/saldo. Isto serializa movimentos de produtos diferentes dentro do mesmo tenant e pode limitar throughput em empresas com muitos operadores/caixas. É uma escolha explícita de consistência na primeira versão, não um bug confirmado. Só substituir por locks mais granulares após testes MySQL concorrentes, mantendo idempotência, criação do saldo e prevenção de stock negativo.
2. **P1 — formulários carregam catálogos completos.** `FaturaController::criar()` carrega todos os clientes e produtos elegíveis com `get()`; `Atelier\PedidoController::criar()` carrega todos os clientes, utilizadores e produtos; `mostrar()` também volta a carregar catálogos de produtos completos. `StockController::index()` carrega todos os produtos com saldo para calcular indicadores. Em tenants com milhares/dezenas de milhares de registos, isto aumenta memória, tempo de resposta e tamanho do HTML/JSON. Evoluir para pesquisa/autocomplete paginado no servidor, limites explícitos e consultas agregadas de indicadores.
3. **P2 — filtros de data usam `whereDate`.** `StockController` e `ArmazemStockRelatorioController` aplicam `whereDate(created_at, ...)`. A função sobre a coluna pode impedir o uso eficiente de índices B-tree normais em alguns motores. Preferir limites de timestamp (`>= início do dia`, `< dia seguinte`) e confirmar com `EXPLAIN` no MySQL/MariaDB real.
4. **P2 — índices de documentos podem não acompanhar consultas mais frequentes.** A migration inicial de faturas/recibos cria `(empresa_id, estado)`, mas não declara índice por `data_emissao` nem composto para `empresa_id + data_emissao`; os painéis filtram por estado e mês de emissão e calculam count/sum. A lista de faturas ordena por `id` e filtra por estado. Não adicionar índices por suposição: medir planos/volume, avaliar índices compostos e custo de escrita/armazenamento.
5. **P2 — pesquisa textual com wildcard inicial.** Faturas, pedidos e relatórios usam `LIKE '%termo%'` em número, descrição, motivo ou nome de cliente/produto. Índices B-tree comuns não resolvem eficientemente wildcard inicial; a pesquisa pode degradar com catálogos grandes. Avaliar prefix search, FULLTEXT ou mecanismo dedicado conforme língua, relevância e suporte do motor, preservando isolamento por empresa.
6. **P2 — indicadores repetem consultas agregadas.** O painel de Faturação executa contagem e soma mensal de faturas, soma de recibos, contagem de rascunhos e listas recentes; o painel Core calcula KPIs por módulo. São consultas delimitadas por tenant, mas não há cache de leitura/invalidadores demonstrados nesta amostra. Medir latência antes de cachear; qualquer cache deve incluir empresa, permissões, filtros e versão/invalidar após emissão, recibo, alteração de pedido/sessão.
7. **P2 — cache e filas dependem de configuração de produção.** Os defaults são stores database para cache e queue; Redis está disponível mas não é o default. A fila database e cache database partilham a infraestrutura relacional se não forem alterados, podendo aumentar contenção com tráfego e jobs. Definir backend de produção com base em benchmarks, não mudar automaticamente para Redis sem validar persistência, locks, retry_after, after_commit e operação.
8. **P2 — exportações e tarefas em lote exigem limites.** O CSV do Armazém já faz streaming, mas a consulta continua a percorrer todos os saldos correspondentes; exportações SAF-T geram XML em memória e recolhem documentos/linhas para construir o ficheiro. Para tenants grandes, medir pico de memória/tempo e considerar geração assíncrona, limites de período, chunking e armazenamento temporário privado sem alterar a sequência fiscal.
9. **P2 — falta evidência de profiling e testes de carga.** Não foi encontrada prova nesta auditoria de `EXPLAIN` guardado, benchmark por endpoint, teste de carga multi-tenant, medição de p95/p99, teste de crescimento de catálogos ou política de orçamento de consultas. Não foi possível determinar se os índices actuais são suficientes nem quantificar capacidade máxima.

### Plano de validação antes de optimizar

- Criar dataset de carga realista por tenant (p.ex. 10k/100k clientes/produtos/documentos e histórico de movimentos) e múltiplos tenants, sem dados pessoais reais.
- Medir endpoints críticos: painel Core/Faturação, listagens e pesquisa de faturas/pedidos, formulário de criação, stock e relatório, agenda de sessões, exportação SAF-T e CSV.
- Recolher `EXPLAIN`/`EXPLAIN ANALYZE` em MySQL/MariaDB para queries reais; comparar índices candidatos, linhas examinadas, sort temporário e uso de índices.
- Medir p50/p95/p99, throughput, memória PHP, CPU, conexões DB, locks/deadlocks, tempo de fila e taxa de retry; testar com operadores concorrentes da mesma empresa e empresas diferentes.
- Adicionar testes de regressão para paginação/autocomplete, isolamento multi-tenant, ordenação/filtros, precisão fiscal e concorrência antes de qualquer alteração de consulta/índice.
- Definir perfis de carga e metas de serviço antes de escolher Redis, read replicas, workers separados ou particionamento.

Esta etapa foi uma auditoria estática de ficheiros e migrations na branch documental. Não foram executados `EXPLAIN`, benchmarks, testes de carga nem alterações funcionais; os riscos acima são candidatos a medição, não problemas de produção confirmados.

## Nova auditoria — integridade dos dados, migrations e ciclo de vida da base de dados (30/12/2026)

### Base de dados suportada e diferenças entre drivers

A configuração Laravel disponibiliza SQLite, MySQL/MariaDB, PostgreSQL e SQL Server, mas o guia de produção define MySQL/MariaDB como destino suportado e exige utf8mb4, modo estrito e relógios sincronizados. O default de desenvolvimento é SQLite. A existência de configurações para outros drivers não constitui prova de compatibilidade integral: as migrations fiscais inspeccionadas contêm ramos específicos para MySQL e SQLite, e algumas alterações de FK (CASCADE→RESTRICT) só são aplicadas em MySQL. PostgreSQL e SQL Server não devem ser considerados suportados em produção sem uma matriz de migrations, triggers, locks e testes próprios.

### Migrations e rollback

O script scripts/verificar-migracoes.sh exige MySQL e executa migrate:fresh, verifica alguns triggers/FKs, tenta rollback do número de migrations novas face a origin/main, reaplica migrations e testa uma actualização da schema da main. O script declara expressamente que deve usar uma base descartável. O guia de operação bloqueia comandos destrutivos em produção, incluindo migrate:rollback.

**Limites encontrados no próprio verificador:**
- A protecção do script é a confirmação de que o driver é MySQL; não encontrei validação adicional do nome/identificador da base, nem confirmação interativa de que a base é descartável. Um .env apontado por engano a uma base real continua a ser risco operacional grave, porque migrate:fresh elimina tabelas.
- A contagem de migrations novas usa o glob */database/migrations/*.php; não inclui migrations na raiz database/migrations/. Se existirem migrations novas fora das pastas de módulos, o número usado no rollback pode não representar todas as migrations adicionadas.
- migrate:rollback --step=N reverte as últimas N migrations registadas, não selecciona migrations pelo nome nem garante, por si só, que só reverta ficheiros adicionados pela branch. A suposição de que todas as novas migrations são as últimas precisa de ser verificada contra a ordem efectiva e o batch.
- O ensaio opcional com dump compara apenas contagens de facturas, recibos e linhas de factura antes/depois; não prova integridade de todas as tabelas, relações, hashes, anexos, sequências, estados ou conteúdo.
- A verificação de triggers/FKs cobre uma lista fixa de nomes/tabelas; não é inventário completo de todas as constraints e triggers do projecto.

Estes pontos não demonstram que uma migration concreta esteja errada, mas significam que o script não deve ser tratado como garantia universal de rollback seguro ou preservação integral de dados. Antes de usar, confirmar manualmente host/base de dados, snapshot restaurável, lista exacta de migrations novas e plano de rollback. Recomenda-se endurecer o verificador com allowlist explícita de bases descartáveis, detecção das migrations novas em todos os caminhos, validação de ordem/batch e comparação de integridade mais abrangente. Não executar migrate:fresh ou rollback contra dados reais.

### Retenção, eliminação e crescimento

- A empresa usa eliminação lógica (SoftDeletes) e o ciclo de vida Core documenta encerramento/restauro, preservando registos; documentos fiscais emitidos não usam SoftDeletes e têm protecções de imutabilidade.
- As tabelas de negócio incluem políticas mistas de FK: algumas relações usam CASCADE para dados operacionais dependentes, outras RESTRICT para impedir remoção de entidades referenciadas. Nas tabelas fiscais centrais, a conversão de FKs da empresa para RESTRICT foi confirmada apenas no ramo MySQL de migrations já auditadas; SQLite mantém diferenças conhecidas. Não inferir que eliminar fisicamente uma empresa seja operação normal ou segura.
- queue:prune-failed está agendado para remover jobs falhados com mais de 720 horas (30 dias), configurável; tokens Sanctum expirados e tokens de reset também têm limpeza agendada. O histórico de Activitylog não tem limpeza agendada, por decisão de retenção legal/fiscal ainda pendente.
- Não foi demonstrada política executável e uniforme para retenção/expurgo de webhooks, pagamentos, submissões AGT, Outbox, sessões, cache, anexos e registos de auditoria. A retenção destes dados deve ser definida por categoria, finalidade, obrigação legal, prazo, anonimização/eliminação e necessidade de investigação.
- A eliminação lógica da empresa não equivale a anonimização nem a expurgo dos dados pessoais. A política para clientes, utilizadores, convites, ficheiros e dados fiscais tem de preservar obrigações fiscais, cadeia de auditoria e direitos dos titulares; não apagar documentos fiscais para cumprir um pedido genérico de eliminação.

### Conclusão e prioridade

**P1 operacional:** reforçar a barreira contra execução acidental de migrate:fresh no script e documentar rollback real por migration/batch; manter backups restauráveis antes de alterações de schema.
**P1 de governação:** aprovar matriz de retenção/eliminação por classe de dados, incluindo Activitylog, webhooks, pagamentos, Outbox, AGT, anexos e dados de tenant.
**P2 técnico:** produzir matriz de compatibilidade por driver e rever migrations com efeitos irreversíveis/assimétricos; melhorar testes de upgrade com dados representativos e validação de relações/conteúdo, não apenas contagens.

A auditoria foi estática, baseada no código e documentação da branch. Não foram executadas migrations, rollback, migrate:fresh, testes de base de dados ou ensaios de restauro nesta etapa. Não foram feitas alterações funcionais.


## Nova auditoria — encerramento, restauro, eliminação e preservação de dados do tenant (30/12/2026)

### O que o encerramento lógico faz realmente

A gestão da plataforma usa `CicloDeVidaEmpresaService`: bloqueia a linha da empresa numa transacção, define `deleted_at` e revoga tokens Sanctum e sessões dos utilizadores da empresa. O login e o middleware tenant recusam o acesso enquanto a empresa estiver eliminada. A operação é idempotente. O restauro remove `deleted_at`, mas não repõe tokens nem sessões antigos; os utilizadores podem voltar a autenticar-se com as credenciais ainda existentes. Os comandos `core:empresa-eliminar {id} --confirmar` e `core:empresa-restaurar {id}` existem, e o painel da plataforma usa o serviço e regista a operação no PlatformAuditLogger.

Os testes encontrados cobrem eliminação/restauro idempotentes, preservação da linha de utilizador, isolamento entre empresas, bloqueio de login/API, revogação de tokens, remoção de sessões e não exposição do NIF nos logs operacionais. A leitura dos ficheiros de teste confirma a existência da cobertura, mas estes testes não foram executados nesta auditoria.

### O que não acontece automaticamente

- A eliminação lógica não cancela nem liquida a subscrição, não reembolsa pagamentos, não emite documento fiscal, não elimina clientes/utilizadores e não apaga anexos. Não foi encontrado no serviço um workflow de encerramento comercial/financeiro coordenado com Subscrições e Faturação.
- Não existe anonimização de clientes ou utilizadores neste fluxo. Também não foi encontrado um pedido de eliminação/portabilidade por titular, nem um processo de revisão legal que distinga dados fiscais obrigatórios de dados pessoais dispensáveis.
- Não foi encontrado agendamento de purga definitiva de empresas eliminadas nem prazo de retenção associado a `deleted_at`. O NIF permanece reservado enquanto o registo existir; isto é coerente com a intenção documentada, mas exige política de retenção e procedimento de excepção formal.
- A restauração torna novamente elegíveis para login os utilizadores que continuam activos na tabela. Tokens e sessões antigos não regressam, mas o serviço não revê utilizadores, papéis, convites, estado comercial, subscrição ou adesões antes de restaurar. Deve existir checklist de reactivação e aprovação explícita quando o encerramento foi por fraude, pedido de titular ou obrigação legal.

### Risco de eliminação física e cascatas

A eliminação normal é lógica; não foi localizado `forceDelete` no fluxo de gestão da plataforma. Porém, várias migrations históricas definem `cascadeOnDelete` para `empresa_id`, incluindo pagamentos/subscrições, convites, clientes/produtos, armazéns e tabelas fiscais centrais. Migrations posteriores alteram algumas FKs fiscais para RESTRICT em MySQL, mas a protecção não é uniforme entre drivers e tabelas. Uma eliminação física directa pode, conforme a tabela/driver, apagar dados dependentes em cascata ou falhar por RESTRICT. Portanto, não executar `forceDelete`, SQL DELETE directo nem rotina genérica de purga em empresas com histórico sem inventário e plano de retenção/restauro validados. A anotação na migration fiscal 000025 determina que empresas com documentos fiscais devem ser encerradas logicamente e retidas até confirmação do prazo legal.

### Lacunas e prioridades

1. **P1 — workflow de encerramento comercial:** definir se eliminar tenant deve suspender/cancelar subscrição, bloquear cobranças futuras, preservar pagamentos/documentos, tratar valores em dívida e notificar as partes. O estado de acesso e o estado financeiro não devem ser confundidos.
2. **P1 — retenção e direitos dos titulares:** criar matriz por categoria de dados com base legal, finalidade, prazo, responsável, bloqueio legal, anonimização e eliminação; separar documentos fiscais e trilhos de auditoria dos dados de contacto e conteúdo operacional.
3. **P1 — purga protegida:** se vier a existir purga, exigir período de espera, aprovação dupla, prova de backup/restauro, relatório de dependências, simulação sem escrita e execução por lotes auditada; nunca usar CASCADE como política de retenção.
4. **P2 — restauro seguro:** checklist que reveja estado de subscrição, utilizadores activos, convites pendentes, módulos, credenciais e eventuais bloqueios legais antes de devolver acesso. Considerar invalidar convites anteriores no encerramento ou no restauro, segundo política explícita.
5. **P2 — cobertura:** acrescentar testes de encerramento com pagamentos/subscrições e documentos fiscais existentes, convites, anexos, jobs em fila, e verificar que o tenant não volta a receber notificações ou tarefas indevidas durante a eliminação.

**Conclusão:** o mecanismo actual é uma suspensão lógica de acesso, não um encerramento integral de conta nem uma política de privacidade/retention. Preserva dados e revoga credenciais de sessão/API, mas não resolve sozinho obrigações financeiras, retenção, anonimização, portabilidade ou purga. Auditoria estática; sem alterações funcionais e sem execução de testes.


## Nova auditoria — ficheiros privados, anexos, uploads e ciclo de vida do armazenamento (30/12/2026)

### Configuração e fronteira público/privado

`config/filesystems.php` define o disco `local` em `storage/app/private` (com `serve=true`), o disco `public` em `storage/app/public` e um disco S3 configurável. O link público `public/storage` aponta apenas para `storage/app/public`. Portanto, o disco `local` não é uma pasta publicada pelo symlink, mas `serve=true` significa que a aplicação pode servir ficheiros por rotas Laravel; a autorização de cada rota continua essencial. A configuração S3 existir não prova que os módulos guardem nele nem que a migração para S3 esteja concluída.

### Atelier — fotografias dos pedidos e portfólio

- Fotografias de pedidos são guardadas no disco `local`, em caminhos separados por `empresa_id`, e servidas pelo controlador próprio. Foi localizada migration de 14/10/2026 para mover fotografias históricas de `public` para `local`.
- A migration percorre registos e, por ficheiro, tenta copiar stream para o disco privado; se o destino existir, apaga o original público. A falha é registada e não interrompe a migration, pelo que uma migration pode terminar com alguns ficheiros ainda públicos. No código inspeccionado, a cópia não compara checksum/tamanho antes de apagar a origem e o stream não está protegido por `finally`. Isto é uma lacuna de robustez da migração histórica, não prova de ficheiros actualmente perdidos.
- Existe `atelier:fotos-legadas-limpar`, que por omissão só diagnostica. Com `--confirmar`, verifica referências, cópias privadas e checksums, coloca ficheiros sem referência em quarentena privada e só depois remove originais públicos. Exige backup e janela de manutenção na própria documentação do comando. Não foi executado.
- `atelier:eliminar-dados-cliente` elimina dados específicos do Atelier (medidas, CRM/consentimento, fotos de pedidos, envios de campanhas e notificações), mantém cliente/pedidos/facturas/recibos e bloqueia novas notificações até reactivação explícita. Bloqueia a operação se encontrar notificações em processamento. A eliminação da BD e a remoção física dos ficheiros acontecem em fases diferentes; se a limpeza do disco falhar depois do commit, podem ficar ficheiros órfãos. Não há registo durável de cada falha de remoção nem rotina geral de reconciliação de órfãos identificada.
- Fotografias do portfólio são intencionalmente públicas. A política de consentimento, direitos de imagem, remoção após retirada de consentimento e cache/CDN deve ser distinta da política das fotos privadas dos pedidos.

### Estúdio de Música — masters e previews

- Masters de áudio são guardados no disco `local`, sob `estudiomusica/versoes-audio/{empresa_id}`, com limite de upload de 50 MB e validação MIME baseada no conteúdo. O acesso do cliente passa pelo portal com token; o original só é disponibilizado para download depois de quitação e aceitação dos termos. Antes disso, é servida uma preview de menor qualidade.
- A geração da preview usa ficheiro temporário, lock por versão e move para o destino final; isto reduz leituras parciais e geração concorrente. Os ficheiros temporários são removidos em falhas normais do processo.
- Se a criação do registo de versão falhar, o controller tenta apagar o master. Não há transacção atómica entre filesystem e BD; uma falha no delete pode deixar ficheiro órfão. Também não foi encontrado no âmbito inspeccionado um processo completo de eliminação de masters e previews quando um projecto/faixa/cliente é apagado ou quando expira a retenção. A remoção deve preservar masters sujeitos a contrato, direitos de autor ou litígio.
- O middleware de portal e a autorização por cliente protegem a associação do ficheiro ao projecto, mas mantém-se a lacuna já documentada de política de acesso do portal após desactivação do módulo/subscrição.

### Faturação — evidências e SAF-T

- Evidências de adquirente em notas de crédito são guardadas no disco `local`, com UUID, caminho por empresa/nota, MIME, tamanho e SHA-256. Download verifica a nota e a evidência no mesmo `empresa_id`, exige ficheiro existente e envia `private, no-store` e `nosniff`. A criação tenta apagar o ficheiro se a transacção da BD falhar.
- Tal como noutros uploads, a BD e o filesystem não partilham transacção: se a compensação de delete falhar, pode sobrar ficheiro sem linha. Não foi localizada reconciliação automática de anexos órfãos nem teste abrangente de falha do disco, download cross-tenant e checksum após restauro.
- SAF-T e respectivos metadados são escritos no disco `local`, por empresa, incluindo resultados rejeitados/diagnóstico. A geração guarda SHA-256 e tamanho no JSON de metadados. O download passa por rota autenticada e deriva o caminho a partir da empresa do utilizador. Não foi localizada política de expurgo/arquivo por prazo para SAF-T validado, rejeitado ou diagnóstico; estes ficheiros podem crescer e contêm informação fiscal sensível.

### Operação, backup e recuperação

- O armazenamento local em `storage/app/private` exige volume persistente, permissões restritas e backup coordenado com a base de dados. Um deployment multi-instância com discos locais separados pode fazer com que um ficheiro carregado numa instância não exista noutra; a documentação já exige armazenamento privado persistente, mas não há evidência de volume partilhado ou S3 operacional/testado.
- Restaurar apenas a BD ou apenas os ficheiros pode quebrar referências: registos sem ficheiro, ficheiros sem registo, previews sem master e evidências sem documento. O plano de backup deve cobrir DB, `storage/app/private`, chaves fiscais e versão/configuração compatíveis, com manifesto/checksum e ensaio de restauro conjunto.
- Não foram executados uploads, migração de ficheiros, limpeza legada, eliminação de dados, downloads, backups ou testes de restauro nesta auditoria.

### Lacunas e prioridades

1. **P1 — migração histórica Atelier:** criar inventário de fotos ainda públicas, validar cópia por checksum antes de apagar origem e registar falhas por ID/caminho de forma recuperável; executar a limpeza apenas após backup validado e janela aprovada.
2. **P1 — armazenamento multi-instância:** decidir e testar volume partilhado ou S3 para todos os módulos; confirmar que `local` não é efémero em deploys/containers e que workers/HTTP partilham o mesmo armazenamento.
3. **P1 — reconciliação:** implementar inventário periódico de referências BD↔filesystem para fotos, masters, previews, evidências e SAF-T; separar órfãos, ausências, checksum divergente e ficheiros temporários, sem apagar automaticamente antes de quarentena/revisão.
4. **P1 — backup/restauro:** provar restauração conjunta de BD + ficheiros + chaves, com checksums e testes de acesso por tenant.
5. **P2 — retenção:** definir prazos por classe (portfólio público, fotos de pedido, masters/previews, evidências fiscais, SAF-T validado/rejeitado e temporários), com bloqueio legal e auditoria de eliminação.
6. **P2 — atomicidade:** adoptar padrão de staging/outbox para uploads e remoções, com estados pendentes, retries e reconciliação; não assumir que transacção SQL inclui operações de filesystem.

**Conclusão:** existem boas protecções de acesso e caminhos privados por tenant, e já há ferramentas específicas de migração/limpeza no Atelier. Contudo, armazenamento, BD e backup não são uma unidade transaccional; falta evidência de reconciliação, retenção uniforme e restauro conjunto. Auditoria estática; nenhuma alteração funcional nem execução de comandos/testes.


## Nova auditoria — notificações, e-mail, WhatsApp, SMS e Outbox (30/12/2026)

### Outbox central do Core

- `notification_outbox` e `notification_attempts` são tabelas centrais; cada notificação pertence a uma empresa, a chave única é `(empresa_id, idempotency_key, channel)` e as tentativas têm FK composta que impede associação a uma Outbox de outra empresa.
- `recipient` e `payload` são cifrados por casts Eloquent e ocultados no serializador; `provider_response` e metadata de tentativas são JSON não cifrado ao nível do modelo. O desenho dos canais inspeccionados evita gravar corpo bruto/contacto completo em logs, mas deve manter-se uma revisão dos metadados de fornecedores antes de os persistir.
- Dispatcher exige tenant activo ou bypass explícito com `empresa_id`, rejeita ID diferente do tenant, valida canal, destinatário e chave idempotente. Repetição com mesma chave e dados diferentes é recusada.
- Processor repõe contexto tenant, bloqueia a linha, usa lock token/lease, grava tentativa e não reenvia mensagens já aceites. Timeout/resultado indeterminado e worker interrompido passam a `unknown_result`, sem retry automático. Falhas definitivas e retries são classificados.
- `notifications:recover` corre a cada minuto com `--min-age=60`, sem sobrepor execuções; reagenda pendentes paradas e transforma leases abandonados em resultado desconhecido. Existem comandos para listar/resolver desconhecidas e a resolução manual exige motivo e confirmação explícita do risco para `requeue`.
- Lacuna de auditoria: `notifications:resolve-unknown` regista decisão/motivo/data em metadata e logs, mas não exige nem persiste identidade de operador (ID de utilizador/superadmin). A execução é por comando CLI; a responsabilidade operacional depende de controlo externo do acesso ao terminal. Recomenda-se registo de actor verificável e trilho de aprovação para reenvio.

### Atelier

- Existe caminho legado de notificação directa, fora da Outbox, e caminho moderno pela Outbox. O caminho Outbox valida cliente/empresa, bloqueio após eliminação de dados e consentimento de marketing novamente no momento do envio; chave idempotente e reconciliação de campanhas reduzem duplicações.
- O caminho legado `NotificadorClienteService::notificar()` envia e-mail com `Notification::route()->notify()` e chama WhatsApp/SMS directamente. Campanhas têm fluxo próprio de envio síncrono e reconciliação. A coexistência dos dois caminhos significa que garantias de idempotência, observabilidade, consentimento e estado de entrega não são uniformes em todos os casos.
- Os canais WhatsApp/SMS são implementações genéricas ainda não validadas contra fornecedor real; a documentação indica por omissão apenas mail. Transferência internacional é bloqueada sem autorização configurada. Falhas de canal são registadas sem número completo e sem corpo bruto de resposta.
- `ConsentimentoNoEnvio` verifica consentimento para mensagens cujo payload identifica finalidade `marketing`; mensagens transaccionais não são bloqueadas por consentimento promocional, o que é correcto apenas se a finalidade e a base jurídica estiverem classificadas correctamente em cada chamada.

### Estúdio de Música

- Lembretes de sessão usam Outbox central, chave idempotente determinística por sessão/janela/destinatário/conteúdo e escolhem um canal de telefone autorizado, evitando fallback WhatsApp→SMS após timeout.
- Outros avisos gerais usam ainda `EnviarMensagemClienteJob` legado. O job é cifrado na fila (`ShouldBeEncrypted`) e recebe telefone/e-mail/texto como escalares, mas não transporta `empresa_id`, cliente_id, finalidade, consentimento nem estado do módulo; não há verificação no `handle()` de que o Estúdio continua activo ou que o cliente ainda pode receber mensagens. Um job já despachado pode executar/repetir após desactivação ou alteração de contacto/consentimento. Isto é risco de ciclo de vida e governança, não evidência de envio indevido já ocorrido.
- O job legado tenta WhatsApp, depois SMS se falhar, e e-mail sempre; resultado indeterminado impede fallback/retry de telefone, mas se e-mail falhar após telefone ter sido aceite, o retry do job pode tentar novamente telefone, pois não há estado por canal persistido. Isso pode duplicar o canal telefónico em cenário de falha parcial. A Outbox evita este desenho ao manter estado por notificação/canal.
- `NotificacaoEstudioService::enviar()` devolve sucesso quando o job é enfileirado, não quando o fornecedor aceita/entrega; a própria documentação esclarece essa diferença. Não tratar dispatch como entrega.
- Adaptadores Outbox do Estúdio verificam transferência internacional APD e consentimento promocional no momento do envio. O contrato legado WhatsApp/SMS devolve apenas booleano e não fornece ID do fornecedor, pelo que `accepted` significa apenas aceitação reportada pelo adaptador, não entrega confirmada.

### Privacidade, retenção e entrega

- Os canais e modelos escondem destinatário/payload de serialização comum e os dados principais da Outbox estão cifrados; ainda assim, fila, backups e APP_KEY tornam-se parte da superfície de recuperação. A rotação/perda da APP_KEY pode afectar a leitura de contactos e payloads históricos.
- Não foi localizada política de retenção/expurgo para `notification_outbox` e `notification_attempts`. Guardam contactos cifrados, payloads, estados, IDs de fornecedor, timestamps e erros. A FK `empresa_id` usa cascadeOnDelete, pelo que um hard delete físico da empresa apaga histórico da Outbox e tentativas; a eliminação normal da empresa é soft delete. É necessária decisão sobre retenção fiscal/contratual, privacidade, auditoria e eliminação antes de purge físico.
- Estados `accepted`, `delivered` e `read` distinguem aceitação pelo fornecedor de confirmação de entrega/leitura quando o canal suporta tais eventos. Não foi provada cobertura uniforme de webhooks de estado para todos os canais; em vários adaptadores só existe aceitação local e ausência de provider_message_id.
- E-mail de convite Core é enviado directamente fora da Outbox depois da transacção; não beneficia da mesma idempotência/reconciliação. Isto não prova duplicação, mas a garantia central não cobre todos os e-mails do produto.

### Testes localizados e lacunas

- Foram localizados testes `NotificationProcessorTest`, `OutboxRecuperacaoAgendadaTest`, `OutboxResultadoDesconhecidoTest`, `ListarNotificacoesDesconhecidasTest`, `EstudioEmailOutboxChannelTest`, `NotificacaoEstudioServiceTest`, `CanaisTimeoutIndeterminadoTest` e testes de consentimento/reconciliação de campanhas.
- Cobrem idempotência, isolamento tenant, lease, falha/resultado desconhecido, não reenviar aceite, consentimento e reconciliação. A existência dos testes não significa que tenham sido executados nesta auditoria.
- Lacunas a confirmar/cobrir: falha parcial por canal no job legado do Estúdio (telefone aceite + e-mail falha), alteração/revogação de consentimento entre dispatch e execução em todos os fluxos promocionais, desactivação do módulo com jobs já enfileirados, expurgo/retensão da Outbox, actor de resolução manual, e callbacks/webhooks de entrega por fornecedor.

### Prioridades

1. **P1 — unificar envios:** migrar avisos gerais do Estúdio e fluxos legados do Atelier para Outbox central, com finalidade, cliente, empresa, consentimento, chave idempotente e estado por canal; retirar fallback que possa repetir canal aceite.
2. **P1 — ciclo de vida:** decidir política para notificações já enfileiradas quando serviço/empresa é suspenso, cliente apagado ou contacto/consentimento alterado; revalidar contexto no momento do envio sem cancelar avisos legais/contratuais obrigatórios.
3. **P1 — resolução manual:** guardar actor autenticado/identificável, motivo, evidência do fornecedor e aprovação adicional quando se escolhe `requeue` com risco de duplicação.
4. **P2 — retenção:** definir prazos por categoria e anonimização/expurgo seguro de destinatários/payloads sem destruir evidência necessária; incluir backups e APP_KEY no procedimento.
5. **P2 — entrega real:** confirmar quais fornecedores suportam callback de delivered/read, IDs de mensagem, idempotência e consulta de estado; não confundir `accepted` com entrega.
6. **P2 — testes:** adicionar cenários de falha parcial, revogação tardia, jobs após desactivação e retenção/expurgo; executar em CI e staging antes de declarar concluído.

**Conclusão:** a Outbox central já oferece bons mecanismos de isolamento, cifragem dos dados principais, idempotência, retries controlados e prevenção de duplicação em resultados indeterminados. Porém, coexistem caminhos legados fora da Outbox e faltam política de retenção e actor verificável para decisões manuais. Auditoria estática; nenhuma alteração funcional nem execução de testes ou envio real.


## Nova auditoria — autenticação, recuperação de conta e ciclo de vida de credenciais (30/12/2026)

A leitura das rotas, controladores e serviços do Core confirmou:

- **Login e recuperação:** login tem limite geral de 20/min por IP; o desafio 2FA tem limites próprios por utilizador+IP e por utilizador. O pedido de recuperação tem throttle 5/min e resposta uniforme para conta inexistente, inactiva ou existente. A documentação CORE-03 já assinala que o envio síncrono só ocorre para contas existentes, podendo criar diferença de tempo observável; não foi medido timing nesta auditoria. O broker usa tokens com validade de 60 minutos e throttle de 60 segundos. A redefinição aplica regra de palavra-passe Laravel, exige confirmação, só permite conta activa, roda remember_token, revoga tokens Sanctum e invalida sessões antigas através de AuthenticateSession. A sessão actual não é explicitamente terminada no fluxo de reset por e-mail; o hash da palavra-passe deve invalidar as restantes no pedido seguinte.
- **Verificação de e-mail:** ligação assinada, validação de ID/hash do utilizador, throttle 6/min e reenvio também limitado. A exigência global continua desligada por omissão e é configurável; convites e reset marcam o endereço como verificado por prova de controlo da caixa.
- **Convites:** token aleatório de 64 caracteres, apenas SHA-256 guardado na BD, validade configurável (7 dias por omissão), token de uso único, revogação do convite pendente anterior para o mesmo e-mail e respostas 404 equivalentes para token inválido/expirado/revogado/usado. O papel e e-mail vêm do convite, não do formulário. A aceitação bloqueia empresa e convite, volta a verificar limite de utilizadores, cria o utilizador, atribui papel e marca convite aceite; a constraint única trata corrida de registo do mesmo e-mail. O serviço revalida actor, permissão e limite.
- **2FA:** TOTP RFC 6238, 6 dígitos/30 s, janela ±1, passo não reutilizável sob lock de utilizador; 8 códigos de recuperação, HMAC-SHA256, uso único sob lock. Segredo e códigos cifrados na BD. O desafio limita tentativas por utilizador+IP e também por utilizador; os códigos de recuperação passam pelo mesmo limite. Activar, desactivar e regenerar pedem palavra-passe actual. A política de 2FA por empresa existe; obrigatoriedade por papel continua pendente.
- **Sessões e tokens:** a gestão por dispositivo usa tabela sessions, identifica a sessão actual e permite terminar uma sessão específica com reautenticação; terminar outras sessões e alterar palavra-passe revoga tokens API. Reposição administrativa de 2FA roda remember_token, apaga configuração 2FA e revoga tokens API e sessões web do utilizador-alvo. Confirmar activação de 2FA também revoga tokens anteriores.
- **Desactivação de utilizador:** a rota de alternar activo está protegida por permissão de gestão, mas a auditoria ainda não concluiu o percurso completo do método de serviço e respectivos efeitos em sessões, tokens, convites pendentes e jobs. Não declarar revogação automática integral sem concluir essa verificação.

### Lacunas e riscos residuais

1. **P1 — ciclo de vida da conta desactivada:** concluir e testar se desactivar utilizador revoga imediatamente sessões web, tokens Sanctum e credenciais remember-me, e se reactivar permite reutilizar credenciais antigas. A rota/middleware deve bloquear imediatamente qualquer conta inactiva, mesmo antes da limpeza física das credenciais.
2. **P1 — envio de convites:** o convite é persistido e a transacção termina antes do envio síncrono. Falha SMTP deixa convite válido sem e-mail; reemitir substitui-o. Migrar para Outbox com idempotência, estado de entrega e reenvio auditável.
3. **P2 — enumeração:** recuperação usa resposta uniforme, mas o envio síncrono apenas para contas existentes pode permitir inferência por tempo. Registo e convites também revelam existência de e-mail por validação/erro; decisão de produto e mitigação temporal ainda pendentes.
4. **P2 — sessões no reset por e-mail:** confirmar por teste de integração o comportamento de todas as sessões database/redis e a sessão que submeteu o reset; a documentação actual descreve invalidação via AuthenticateSession, mas não limpeza explícita de todas as linhas de sessão no controlador.
5. **P2 — rotação APP_KEY:** segredos TOTP cifrados dependem de APP_KEY/APP_PREVIOUS_KEYS; os códigos de recuperação usam HMAC com chave actual e aceitam chaves anteriores. O procedimento operacional de rotação/restauro continua dependente de backup íntegro e teste real.
6. **P2 — evidência de segurança:** vários eventos de autenticação e 2FA usam Log::info; confirmar cobertura de Activitylog/actor, retenção, alertas e correlação sem registar tokens, códigos, segredos ou conteúdo de e-mail.
7. **P2 — política 2FA:** definir se certos papéis (Administrador/Gestor) exigem 2FA, para além da actual configuração por empresa, e cobrir onboarding, recuperação e reposição administrativa.

### Testes localizados / validação

Foram localizados testes separados para login com 2FA, desafio TOTP, gestão da conta/2FA, convites, sessões por dispositivo, reposição administrativa, redefinição de palavra-passe e isolamento multiempresa. A existência dos testes não significa execução nesta auditoria. A pesquisa de código e leitura foram estáticas; não foram executados testes, enviados e-mails, alteradas contas nem revogadas credenciais. A análise específica do método de desactivação de utilizador fica aberta para continuação.


### Complemento — desactivação de utilizador e sessões web

A leitura directa de `UtilizadorController::alternarAtivo()` e `SessaoDispositivoService` fechou parte da lacuna anterior:

- A desactivação é transaccional, bloqueia empresa/actor/alvo, revalida o actor activo e a permissão, impede auto-desactivação, é idempotente e grava auditoria com actor. Ao desactivar, apaga os tokens Sanctum do alvo.
- O middleware `IdentificarTenant` verifica `ativo` em cada pedido autenticado de negócio. Se a conta estiver inactiva, responde 403 para API ou executa logout, invalida a sessão corrente e regenera o token CSRF no browser. Assim, sessões web já abertas deixam de autorizar operações no pedido seguinte; os tokens Sanctum também são apagados na transacção de desactivação.
- **Não existe revogação em massa imediata das linhas de outras sessões** na transacção de desactivação. Essas sessões ficam sem acesso quando fizerem o pedido seguinte e forem interceptadas pelo middleware; os registos podem permanecer até esse momento ou à limpeza/expiração. Falta teste de integração com duas sessões/dispositivos simultâneos e validação do comportamento de remember-cookie. O risco remanescente é de limpeza/garantia operacional, não evidência de bypass de autorização.
- A tabela `convites` guarda hash único do token, empresa, e-mail, papel, validade, aceitação e revogação; não há coluna de estado redundante. A revogação/aceitação é representada por timestamps e scope `pendentes()`.

**Prioridade actualizada:** P1 — acrescentar teste que mantenha sessão web do utilizador, desactive a conta por outro Administrador e tente navegar/submeter pedidos com a sessão antiga; confirmar bloqueio imediato, e decidir se se devem apagar também as linhas de sessão e rodar `remember_token`. Testar igualmente reactivação e garantir que tokens Sanctum anteriores continuam revogados. A implementação actual já apaga tokens API; não foi demonstrada uma falha de acesso após desactivação. Auditoria estática; sem execução de testes.


### Complemento — política de palavra-passe, cookies e verificação de e-mail

A revisão de configuração e rotas confirmou:

- **Palavras-passe novas:** política global usa mínimo de 12 caracteres por omissão, configurável por `CORE_PASSWORD_MIN`, nunca abaixo de 8; em produção acrescenta `uncompromised()` com k-anonymity para verificar palavras-passe conhecidas em fugas. Não impõe regras artificiais de composição. A dependência/indisponibilidade do serviço de verificação e o timeout devem ser validados operacionalmente; não foi feita chamada externa nesta auditoria.
- **Sessão web:** driver por omissão `database`, duração inactiva 120 minutos, cookie `http_only=true`, `same_site=lax`; `secure` e `encrypt` ficam verdadeiros por omissão em produção. São configuráveis por ambiente, pelo que a checklist de produção deve confirmar os valores efectivos depois de carregar config cache. Não foi verificada configuração real de um servidor HTTPS/staging.
- **Verificação de e-mail:** ligações assinadas e limitadas a 6/min; reenvio também 6/min. A exigência global está desligada por omissão (`CORE_EXIGIR_EMAIL_VERIFICADO=false`) e, quando ligada, o middleware tenant aplica-a às rotas de negócio de todos os módulos. O guia de produção recomenda activá-la apenas depois de validar entrega e reenvio.
- **Recuperação:** rotas POST de pedido e redefinição têm throttle 5/min; o broker acrescenta 60 segundos entre emissão de tokens e validade de 60 minutos. A limpeza de tokens expirados está agendada diariamente às 03:35, sem evidência de scheduler activo em produção.
- **2FA:** o desafio limita cinco tentativas por utilizador+IP em cinco minutos e quinze por utilizador em quinze minutos; o estado pendente expira em dez minutos e volta a validar conta activa, empresa disponível e 2FA ainda activo antes de aceitar o código. A política de empresa pode exigir 2FA, mas não foi localizada imposição obrigatória por papel no catálogo/configuração inspeccionados.

**Riscos operacionais a acompanhar:** os valores de cookie podem ser enfraquecidos por overrides de ambiente; a verificação de e-mail e o teste de palavra-passe comprometida dependem de correio/serviço externos; a limpeza diária de tokens depende do scheduler. Não foi detectada falha concreta de configuração em produção porque não existe staging HTTPS nem foi consultado um ambiente de produção. A auditoria é estática; sem testes, chamadas externas ou alteração de configuração.


## Nova auditoria — registo público, primeiro Administrador e convites (30/12/2026)

### Registo de empresa e bootstrap do tenant

- A rota pública POST /registo está no grupo guest e aplica `throttle:5,10` por IP. Não foi localizada nesta rota uma segunda limitação por e-mail, NIF, ASN/dispositivo, CAPTCHA ou honeypot; a protecção anti-abuso observada é essencialmente o limite HTTP por IP. Não foi feito teste de carga nem tentativa real de abuso.
- `RegistarEmpresaRequest` normaliza e-mail do administrador e e-mail da empresa para minúsculas e remove espaços exteriores. Valida nome, NIF alfanumérico com 9–20 caracteres, palavra-passe confirmada, aceitação dos termos e pelo menos um serviço enum válido. O NIF não é normalizado com trim/uppercase antes da validação/gravação; a unicidade depende também da collation do driver. Convém uniformizar normalização e testar MySQL e SQLite, sobretudo porque a regra aceita letras.
- A tabela `empresas` tem NIF único; `users.email` tem unicidade global, não por empresa. Isto impede que o mesmo e-mail seja reutilizado em tenants diferentes. O controller devolve erro genérico quando o serviço falha, e existe teste específico para não revelar se o e-mail já está registado. A constraint de BD continua a ser a protecção final contra corridas.
- `RegistoEmpresaService` cria Empresa em trial, primeiro User, papel Administrador tenant-scoped, permissões Core, adesões de serviço e provisionadores dos módulos dentro da mesma transacção. O primeiro utilizador recebe sempre Administrador pelo serviço; não há campo de papel aceite do formulário. Atelier/Estúdio incluem dependência de Faturação através do catálogo de serviços.
- O trial é atribuído por `CORE_TRIAL_DIAS` (14 por omissão; 0 significa sem fim), gravando estado e data na Empresa. Não foi localizado, neste fluxo, um controlo de elegibilidade que limite um trial por pessoa, NIF, dispositivo ou meio de pagamento; a unicidade do NIF impede repetir exactamente o mesmo NIF, mas não impede criar outra empresa com outro NIF. A política de prevenção de trials abusivos deve ser decidida antes de abrir o registo em escala.
- O registo envia boas-vindas e verificação de e-mail depois da transacção. A falha de envio é registada sem desfazer a conta. O primeiro Administrador fica inicialmente sem `email_verified_at`; contudo, `CORE_EXIGIR_EMAIL_VERIFICADO` está desligado por omissão, pelo que pode aceder às rotas de negócio antes de confirmar a caixa. A documentação de deploy recomenda activá-lo só depois de validar entrega/reenvio. Não confundir envio da ligação com verificação concluída.
- A criação transaccional do tenant e do primeiro Administrador está implementada, mas o teste `RegistoSessaoSeguraTest` simula/mocka `RegistoEmpresaService`; não valida o bootstrap real de papéis, permissões, serviços e rollback. A auditoria anterior localizou teste de repetição do NIF, mas não foi executada qualquer suite nesta etapa. Acrescentar/confirmar testes de integração do serviço real, falha de provisionador e concorrência de NIF/e-mail.

### Convites e limites de utilizadores

- O convite é criado sob lock da Empresa e do actor, valida conta activa/permissão actual e restringe Administrador/Gestor a quem já é Administrador. O e-mail, empresa e papel são obtidos do convite, nunca do formulário de aceitação. O token tem 64 caracteres aleatórios e só o SHA-256 é persistido; convite expira (7 dias por omissão), é de uso único e a aceitação marca o e-mail como verificado por prova de controlo da ligação.
- Convites pendentes reservam vagas no momento da emissão; a aceitação volta a bloquear a Empresa e verifica utilizadores activos antes de criar a conta. Isto serializa aceitações concorrentes e evita ultrapassar o limite. O e-mail de convite continua a ser enviado sincronamente depois do commit: se SMTP falhar, o convite permanece válido mas o destinatário pode não receber a ligação; não existe reenvio Outbox/idempotente identificado.
- A rota pública de visualização do convite tem throttle 30/min e aceitação 10/min. A emissão autenticada tem throttle 20/min e autorização por Policy/serviço. A verificação global de e-mail para utilizadores existentes permanece desligada por omissão.

### Riscos, prioridades e decisões

1. **P1 — abuso do registo/trial:** avaliar defesa adicional para registos automatizados e abuso de trials (limites graduais, reputação/risco, validação de NIF e controlo de elegibilidade), sem introduzir CAPTCHA como dependência sem medir impacto e acessibilidade. O throttle actual por IP é uma primeira camada, não uma política completa de abuso.
2. **P1 — verificação de e-mail:** decidir se o primeiro Administrador deve ficar limitado até verificar o e-mail. Se sim, activar a exigência apenas após validar entrega, reenvio, recuperação e contas existentes; manter rota de verificação acessível sem middleware tenant.
3. **P1 — entrega de convites:** migrar o envio síncrono para Outbox com idempotência, estado de entrega e reenvio auditável; manter o convite persistido e não criar convites duplicados em retries.
4. **P2 — normalização NIF:** normalizar consistentemente antes da validação e gravação e testar unicidade/case sensitivity nos drivers suportados; não endurecer formato sem confirmação da AGT.
5. **P2 — testes de integração:** testar o serviço real de registo, rollback integral em falha de provisionamento, atribuição do primeiro Administrador, adesões/dependências, concorrência de registos com mesmo NIF/e-mail, falha de SMTP e limites concorrentes de convites.
6. **P2 — termos e consentimento:** o formulário exige aceitação dos termos, mas a revisão do fluxo não confirmou persistência de versão, data/hora, texto/identificador da política e evidência do aceite. Verificar o modelo de auditoria/termos antes de afirmar prova jurídica duradoura.

**Conclusão:** o bootstrap tenant é transaccional, o primeiro papel é atribuído pelo servidor e as constraints únicas protegem NIF/e-mail. O controlo público actual limita pedidos por IP, mas não demonstra protecção completa contra bots ou abuso de trials. A verificação de e-mail é enviada mas não exigida por omissão; convites têm bons controlos de token, papel e concorrência, mas o e-mail ainda está fora da Outbox. Auditoria estática; não foram executados testes, enviados e-mails reais ou alteradas configurações/código funcional.


## Nova auditoria — ciclo de vida dos utilizadores e continuidade administrativa

A revisão de `ServicoGestaoPapeis`, `UserPolicy`, `UtilizadorController` e dos testes confirmou que a mudança de papel é transaccional, bloqueia a empresa e relê actor/alvo sob lock. O serviço preserva papéis especializados dos módulos, impede Gestores de gerir contas privilegiadas e impede retirar o papel Administrador ao último Administrador activo. A desactivação é idempotente (o pedido declara o estado final), impede auto-desactivação e revalida actor activo/permissão sob lock; o desenho actual mantém pelo menos um Administrador activo porque um Administrador não pode desactivar a própria conta e um Gestor não pode desactivar um Administrador.

Foi identificada uma corrida de autorização P1 em `UtilizadorController::alternarAtivo()`: a Policy verifica antes da transacção se um Gestor pode gerir o alvo, mas, depois de obter o lock da empresa e reler o alvo, o método não volta a verificar se este entretanto recebeu o papel Administrador/Gestor. Se uma promoção por Administrador ocorrer entre a Policy e a transacção de desactivação, um pedido de Gestor que já passou na Policy pode desactivar uma conta que entretanto se tornou privilegiada. A operação de mudança de papel também bloqueia a empresa, pelo que a correcção deve repetir a regra de hierarquia sobre o alvo actual dentro do lock, sem depender apenas da Policy anterior. Não foi demonstrada exploração em produção; é uma condição de corrida inferida do fluxo estático.

Os testes localizados em `GestaoPapeisUtilizadoresTest` cobrem hierarquia de Gestor, promoção, alteração entre empresas, preservação de papéis especializados e idempotência. Não foi localizado nesse ficheiro um teste específico para impedir a despromoção do último Administrador nem teste concorrente que intercale promoção e desactivação. A cobertura de `alternarAtivo()` também deve provar que o Gestor não consegue desactivar alvo que se tornou privilegiado antes de obter o lock.

Não foi localizado fluxo normal de eliminação física de utilizador, saída voluntária da empresa, transferência de titularidade/responsabilidade administrativa ou substituição formal do primeiro Administrador. O mecanismo existente é desactivar/reactivar e alterar papéis; a empresa não tem, nos modelos inspeccionados, um proprietário separado do papel Administrador. A desactivação revoga tokens Sanctum e o login recusa contas inactivas, mas não apaga explicitamente sessões web nem roda `remember_token`; falta o teste de sessão web já aberta identificado na auditoria anterior. A reactivação não restaura tokens API antigos.

### Prioridades e decisões

1. **P1 — revalidar a hierarquia dentro do lock:** em `alternarAtivo()`, depois de reler o alvo, repetir a regra de Policy para o papel actual e recusar que Gestor desactive Administrador/Gestor. Acrescentar teste de regressão da corrida com transições serializadas; não alterar agora sem PR funcional própria.
2. **P1 — continuidade administrativa:** definir processo explícito de transferência/substituição do Administrador principal, incluindo recuperação quando a única conta Administrador perde acesso, e exigir evidência/auditoria do actor.
3. **P2 — cobertura do último Administrador:** testar que a última conta Administrador activa não pode ser despromovida, desactivada ou removida; testar duas operações concorrentes de alteração de papel.
4. **P2 — ciclo de vida completo da conta:** decidir se a desactivação deve terminar sessões web imediatamente e rodar `remember_token`; testar sessão antiga, API, reactivação e reautenticação.
5. **P2 — eliminação e transferência:** definir retenção, anonimização e referências históricas antes de criar remoção física; não tratar desactivação como transferência de titularidade.

**Conclusão:** a protecção do último Administrador está implementada no serviço de mudança de papel e a desactivação tem bons controlos transaccionais. A lacuna concreta é a falta de revalidação da hierarquia do alvo dentro do lock em `alternarAtivo()`, com potencial corrida entre promoção e desactivação. Não foi localizado fluxo de transferência de titularidade. Auditoria estática; não foram executados testes nem alterado código funcional.


## Nova auditoria — identidade da plataforma e recuperação administrativa do tenant

- O modelo `User` separa superadministrador global de utilizador de tenant: `ehSuperAdminDaPlataforma()` exige simultaneamente `is_super_admin=true` e `empresa_id=null`. O campo `is_super_admin` não é mass assignable; o model documenta que a atribuição deve ser explícita, reduzindo risco de escalada por `create($request->all())`. O registo público cria o primeiro Administrador com papel tenant-scoped, sem permitir ao formulário escolher o papel.
- As rotas globais encontradas em `Core/routes/web.php` e `GestaoEmpresasPlataformaController` permitem listar, eliminar logicamente e restaurar empresas. Não foi localizado neste grupo um endpoint para listar/gerir utilizadores da empresa, redefinir credenciais, atribuir Administrador ou recuperar um tenant sem Administrador activo. O superadministrador da plataforma não é automaticamente membro do tenant nem recebe papel Administrador nele.
- A alteração de papel é protegida em duas camadas: `UserPolicy` e `ServicoGestaoPapeis`. O serviço bloqueia a Empresa e relê actor/alvo sob lock, verifica actor activo e capacidade actual, impede Gestor de gerir contas privilegiadas e impede despromover o último Administrador activo. Preserva papéis especializados. Porém, o teste `GestaoPapeisUtilizadoresTest` não contém caso explícito para a última conta Administrador, nem concorrência de promoção/despromoção. A regra existe no serviço, mas falta prova de regressão dedicada.
- O fluxo global de auditoria `PlatformAuditLogger` exige sessão autenticada de superadministrador e recusa assunto que pertença a um tenant. Isto é coerente com isolamento da auditoria de plataforma, mas significa que uma futura operação de recuperação de Administrador não deve reutilizar esse logger para gravar directamente um utilizador de tenant como assunto; deve definir auditoria tenant-scoped específica, ou evento global sem expor o modelo/atributos do tenant, com actor, motivo, alvo, estado anterior/novo e referência de aprovação.
- A recuperação normal de palavra-passe é pública por e-mail e não atribui papéis. A conta superadministrador pode ser identificada pelo atributo global, mas não foi localizado um processo de break-glass documentado (conta de emergência, dupla aprovação, recuperação offline, rotação de credenciais ou procedimento quando todos os superadministradores perdem acesso). Também não foi localizada política de número mínimo de superadministradores activos ou revisão periódica das contas globais.
- As rotas de segurança da conta estão sob `auth` e `tenant`, sem subscrição activa; a intenção é permitir proteger a própria conta mesmo com subscrição expirada. A revisão estática não executou o fluxo de superadministrador sem empresa, pelo que falta teste explícito de acesso a 2FA, alteração de palavra-passe e sessões para conta global sem contexto tenant.

### Prioridades e decisões

1. **P1 — recuperação de tenant:** definir procedimento de emergência para recuperar o papel Administrador quando não existe Administrador activo ou quando todos perderam acesso. Exigir autenticação forte do superadministrador, motivo, verificação independente da titularidade/representação, dupla aprovação para promoção, notificação aos contactos existentes e auditoria imutável. Não criar endpoint de impersonação genérica nem conceder acesso permanente ao superadministrador.
2. **P1 — proteger e recuperar superadministradores:** inventariar contas globais, exigir 2FA (e idealmente credencial resistente a phishing), limitar número, rever periodicamente e documentar break-glass com armazenamento offline e teste controlado. Confirmar por teste que a recuperação de palavra-passe e as rotas de segurança funcionam com `empresa_id=null`.
3. **P2 — prova da regra do último Administrador:** adicionar testes explícitos de despromoção e concorrência; a regra existe no serviço, mas a cobertura encontrada não a demonstra.
4. **P2 — auditoria de recuperação:** definir logger/evento apropriado para operação plataforma→tenant, sem contornar o isolamento de `PlatformAuditLogger`; guardar actor, motivo, aprovadores, alvo, estado anterior/novo e identificador da intervenção.
5. **P2 — revisão de acesso global:** acrescentar inventário/relatório de superadministradores activos e eventos de criação, desactivação, alteração e recuperação; verificar que nenhum fluxo público ou mass assignment pode definir `is_super_admin`.

**Conclusão:** o modelo distingue correctamente identidade global e identidade tenant e protege a atribuição massiva do privilégio superadmin. A gestão global existente é limitada ao ciclo de vida da Empresa; não há mecanismo explícito de recuperação do Administrador tenant nem procedimento de emergência para perda de todas as contas superadmin. A regra do último Administrador está no serviço, mas carece de teste dedicado localizado. Auditoria estática; não foram executados testes nem alterado código funcional.


## Nova auditoria — permissões delegadas e persistência de concessões

### Controlos confirmados

- O Core desactiva o callback automático de autorização do Spatie e instala `ResolverAutorizacao` em `Gate::before`. Permissões catalogadas exigem conta activa, contexto de empresa igual a `User.empresa_id` e permissão herdada de papel ou concessão individual autorizada. Permissões directas atribuídas ao utilizador pelo Spatie são ignoradas. Abilities não catalogadas continuam para Policies/Gates Laravel.
- O catálogo distingue permissões delegáveis (`utilizadores.ver`, `utilizadores.convidar`, `utilizadores.gerir`), não delegáveis (`utilizadores.permissoes.delegar`) e reservadas (gestão da empresa/serviços e reset 2FA). O resolvedor aplica o teto `PERMISSOES_POR_PAPEL` mesmo quando uma permissão foi atribuída directamente ao papel; Operador não ganha gestão por receber pivot indevido.
- `ServicoConcessaoPermissoes` bloqueia a empresa, relê actor e destinatário sob lock, exige actor activo com capacidade de delegar e possuir a permissão delegada, impede auto-concessão, destinatário inactivo/Admin, permissão fora do catálogo e capacidades acima do teto do papel. Concessão e revogação registam actor, motivo/tempo e evento de auditoria.
- A tabela `concessoes_permissoes` tem uma linha actual por empresa/utilizador/permissão, estado activa/revogada, actor e datas. A migração de integridade valida dados históricos antes de aplicar FKs compostas para garantir que destinatário, concedente e revogador pertencem à mesma empresa. O concedente/revogador têm RESTRICT para preservar referência de auditoria; destinatário tem cascade.
- Testes localizados cobrem permissão directa Spatie ignorada, ausência de tenant, concessão activa/revogada, capacidades reservadas/não delegáveis, teto do Operador, tentativa de auto-concessão, isolamento entre empresas e fluxos HTTP de concessão/revogação. A migração de integridade tem testes para destinatário e concedente de outro tenant. Estes testes foram localizados no código, não executados nesta auditoria.

### Persistência após alteração de papel ou estado

- A desactivação de utilizador muda `ativo=false` e revoga tokens Sanctum, mas não revoga nem suspende linhas em `concessoes_permissoes`. O resolvedor nega todas as permissões catalogadas enquanto a conta está inactiva, pelo que a concessão não permite acesso durante a desactivação.
- A reactivação torna novamente elegível a avaliação de permissões. Concessões ainda activas podem voltar a conceder capacidades se o papel actual voltar a estar dentro do respectivo teto. Não foi localizada expiração temporal automática nem revogação em massa associada à desactivação.
- A mudança de papel também não revoga concessões individuais. O resolvedor aplica o teto actual e nega uma capacidade se o novo papel não a puder ter; se o utilizador voltar a um papel compatível, a concessão antiga pode voltar a produzir efeito. Isto não contorna o teto actual, mas pode surpreender um administrador e reactivar autoridade anteriormente concedida sem nova aprovação.
- `conceder()` usa `updateOrCreate` para reactivar a linha existente e substituir o concedente/motivo/data; o histórico das concessões e revogações depende dos eventos de auditoria, não de uma tabela append-only de versões da concessão. A tabela guarda apenas o estado corrente.
- A revogação revalida o actor delegador e o tenant sob lock, mas não exige que o destinatário esteja activo, o que permite limpar concessões de contas inactivas. A autorização é verificada em tempo real no resolvedor; não depende de cache de concessão persistido.

### Decisões e prioridades

1. **P1 — definir semântica de desactivação/reactivação:** decidir se desactivar utilizador deve revogar todas as concessões individuais (recomendação conservadora para contas privilegiadas) ou apenas suspendê-las e exigir reaprovação explícita na reactivação. A decisão deve ser aplicada no mesmo fluxo transaccional de desactivação e auditada.
2. **P1 — definir semântica de mudança de papel:** ao reduzir autoridade, revogar concessões que deixem de caber no novo papel ou marcá-las suspensas, sem reactivação automática numa futura promoção. Não basta depender apenas do teto dinâmico se o requisito for consentimento renovado.
3. **P2 — histórico imutável:** avaliar separar estado actual da concessão de eventos append-only (concedida, revogada, reactivada, suspensa por mudança de papel, restaurada), com actor, motivo e valores antes/depois. Hoje a auditoria de actividade regista operações, mas a linha actual é actualizada.
4. **P2 — expiração e revisão:** decidir se concessões devem ter `expira_em`, revisão periódica, e alertas para permissões de gestão/convidar. O motivo é opcional e não há prazo automático na implementação inspeccionada.
5. **P2 — testes de transição:** acrescentar testes para concessão activa → desactivação → reactivação, mudança de papel incompatível → papel compatível, re-concessão/actualização de actor, concorrência concessão vs mudança de papel e remoção de utilizador concedente com FKs RESTRICT.

**Conclusão:** a autorização efectiva é fail-closed, tenant-scoped e limitada por papel; permissões directas do Spatie não contornam o Core. A lacuna não é uma escalada directa: concessões individuais permanecem activas durante desactivação/mudança de papel e podem voltar a valer quando a conta/papel se tornam compatíveis. A política de suspensão/revogação e reaprovação precisa de decisão explícita. Auditoria estática; não foram executados testes nem alterado código funcional.


## Nova auditoria — catálogo de serviços, menus e rotas dos módulos

### Catálogo comercial e dependências

- O enum `Modules/Core/app/Support/Servico.php` contém actualmente apenas `faturacao`, `atelier` e `estudio`. A lista é fechada por enum; o formulário de registo e o endpoint de alteração validam contra estes valores. Portanto, o administrador não pode adicionar livremente um serviço arbitrário ou um novo módulo sem alteração de código e migração do catálogo.
- Atelier e Estúdio declaram dependência de Faturação e `Empresa::aderirServicos/definirServicos` acrescentam automaticamente Faturação. A definição desactiva os serviços omitidos, preserva os dados e nunca deixa a lista vazia.
- Armazém é diferente: `Modules/Armazem/module.json` declara dependência técnica de Core e Faturação; `ArmazemServiceProvider` regista o seu provisionador com serviço activador `faturacao`. Não existe caso `armazem` no enum comercial. Assim, ao activar Faturação o provisionador de Armazém corre também; não há uma adesão comercial separada ao Armazém no catálogo actual. Isto precisa de decisão: módulo incluído em Faturação ou serviço seleccionável e tarifável em separado.
- `ServicoController::atualizar` executa alteração de adesões e provisionadores dentro de transacção e regista erro sem reportar sucesso se o provisionamento falhar. O registry executa apenas provisionadores ligados a serviços activos e restaura contexto de tenant/equipa. A rotina é aditiva; não revoga automaticamente todas as permissões de módulos desactivados.

### Rotas e APIs

- Faturação, Atelier e Estúdio têm grupos administrativos com `auth`, `tenant`, `subscricao.ativa` e `servico:<módulo>`, além de permissões específicas. A API Faturação v1 também exige token Sanctum, tenant, subscrição, `servico:faturacao`, throttle e permissão API; no inventário consultado é apenas leitura.
- Armazém é a excepção: todas as rotas web estão em `auth`, `tenant`, `subscricao.ativa` e permissões `armazem.*`, mas não têm `servico:faturacao` nem um middleware de serviço próprio. O provider provisiona permissões e menu do Armazém sempre que Faturação é activada. Como o resolvedor de permissões não substitui a verificação de adesão ao serviço, a protecção actual é indirecta pela permissão provisionada, não uma verificação explícita de entitlement em cada pedido.
- O `MenuRegistry` só verifica adesão quando a rota tem middleware `servico:<valor>`; depois avalia a closure de visibilidade. Os itens de Armazém usam apenas `Acesso::podeAlguma` e as permissões do módulo, logo acompanham a mesma regra implícita do provisionamento.
- As rotas públicas de landing Atelier/Estúdio usam `servico.empresa:<valor>` e falham fechadas com 404 se a empresa não aderiu. A rota de cancelamento de marketing fica intencionalmente fora desse middleware para permitir oposição mesmo após desactivação.
- Portal do cliente do Estúdio usa token + throttle, sem middleware de serviço/subscrição; a validação do token não confirma actualmente `temServico('estudio')` nem `temAcesso()`. Continua a ser a excepção de ciclo de vida já registada na auditoria anterior.

### Painel e consistência da navegação

- `PainelController` calcula indicadores de Faturação, Atelier e Estúdio apenas quando `Empresa::temServico` é verdadeiro; os dados consultados ficam tenant-scoped via modelos. Não apresenta KPI do Armazém nem verifica uma adesão independente deste módulo.
- O menu é derivado das rotas registadas e permissões; esconder um item não protege uma URL. Para os três serviços do enum, middleware de rota é a fonte efectiva de bloqueio. Para Armazém, a fonte efectiva não é a adesão, mas a presença das permissões provisionadas.
- A enumeração fechada e o vínculo implícito Armazém→Faturação significam que a flexibilidade comercial decidida (combinação livre de módulos) ainda não corresponde a um catálogo extensível de módulos com preços/entitlements independentes. Não confundir flexibilidade de seleccionar entre os três valores actuais com catálogo dinâmico de serviços.

### Prioridades e decisões

1. **P1 — fechar o modelo de Armazém:** confirmar se é incluído automaticamente no serviço Faturação ou se deve ser seleccionável/tarifável separadamente. Se separado, adicionar entitlement explícito e middleware próprio às rotas, API, menus, provisionadores e testes; se incluído, documentar a inclusão e manter a dependência de forma explícita e verificável.
2. **P1 — uniformizar enforcement:** exigir que cada módulo comercial tenha middleware de serviço em todas as rotas administrativas/API. Menus e permissões são UX/autorização complementar, não substitutos de entitlement.
3. **P1 — catálogo extensível:** para cumprir a combinação livre de módulos sem editar enum/código a cada novo produto, desenhar catálogo de módulos/serviços administrável, dependências, estado de adesão, preços/versões contratuais e regras de compatibilidade. Preservar separação entre entitlement operacional e snapshot contratual/pagamento já identificada na auditoria de Subscrições.
4. **P2 — testes de matriz:** para cada serviço, testar rota web, API, menu, landing pública, portal por token e jobs pendentes após desactivação; garantir 403/404/redirect coerentes e isolamento por tenant.
5. **P2 — provisionamento e desactivação:** definir o que acontece a permissões, menus, dados e jobs em curso quando um serviço é removido; manter dados, mas bloquear novas operações e downloads conforme política aprovada.

**Conclusão:** os três serviços do enum têm enforcement explícito nas rotas de negócio. Armazém está acoplado ao entitlement Faturação por provisionamento e permissões, sem middleware explícito; e o catálogo é fechado, não uma lista dinâmica de combinações. Não foi alterado código funcional nem executada a suite nesta auditoria.


## Nova auditoria — integridade dos dados na desactivação/reactivação de módulos

### Persistência da adesão e dados

- `Empresa::definirServicos()` calcula dependências, actualiza as adesões pretendidas para `ativo=true` e as restantes para `ativo=false`. Não apaga linhas de `empresa_servicos`, nem executa purge das tabelas/ficheiros dos módulos. A relação é invalidada no model após a alteração.
- `empresa_servicos` tem unique `(empresa_id, servico)` e FK para Empresa com cascadeOnDelete. A migration inicial atribuiu os três serviços existentes a todas as empresas preexistentes para evitar perda de acesso na transição.
- `aderir_em` é preenchido na criação e não é actualizado quando uma adesão desactivada é reactivada; a mesma linha é reutilizada por `updateOrCreate`. Assim, o campo representa a primeira adesão histórica, não a data da reactivação. Não existe histórico append-only de períodos de adesão, desactivação e reactivação na tabela.
- `ServicoController::atualizar()` envolve definição de serviços e provisionamento em transacção externa, com rollback se provisionador falhar. O provisionador corre para serviços activos; a remoção não elimina papéis/permissões já provisionados. O resolver de permissões continua a limitar capacidades pelo papel e contexto de tenant, mas não substitui o middleware de serviço.
- `GerirServicosTest` cobre desactivar sem apagar a linha, reactivar sem duplicar, dependência Faturação, proibição de ficar sem serviços, autorização de Administrador e isolamento entre empresas. `ServicosPublicosTest` confirma que retirar Atelier fecha a landing e impede novos pedidos, mantendo o pedido anteriormente gravado. Testes foram localizados, não executados nesta auditoria.

### Dados e artefactos que permanecem

- A desactivação não elimina clientes, pedidos, projectos, sessões, produtos, movimentos, documentos fiscais, séries, pagamentos, nem ficheiros. É coerente com preservação histórica e reactivação, mas requer política de retenção e autorização para consultas/exportações após cancelamento.
- Ficheiros de Atelier, masters/preview do Estúdio, evidências fiscais e SAF-T são armazenados em paths privados/localizados por empresa. A desactivação do módulo não executa remoção física nem transferência de armazenamento; backups e restauração continuam a ser responsabilidade operacional. A política de acesso é diferente por fluxo: alguns downloads usam rotas protegidas; portal Estúdio por token não volta a validar serviço/subscrição; jobs já despachados como SAF-T/preview podem continuar a processar.
- Jobs de campanhas Atelier revalidam serviço/acesso antes de preparar/enviar; jobs de lembrete e follow-up do Estúdio usam empresas activas do Estúdio. Em contraste, `GerarSafTJob` não revalida entitlement antes de gerar; `GerarPreviewAudioJob` não revalida serviço/subscrição; Outbox/legacy notifications podem prosseguir conforme a política já registada. Isto significa que a desactivação não tem semântica uniforme para operações em curso.
- Portal do cliente do Estúdio mantém a excepção de token: middleware verifica hash/expiração e estabelece tenant, mas não verifica serviço Estúdio nem acesso à subscrição. Links emitidos antes da desactivação podem continuar válidos até expirar. É necessário decidir se acesso de cliente a aprovações, downloads e comentários deve terminar imediatamente ou sobreviver por período de transição.
- Landing pública Atelier valida serviço em cada pedido; a remoção fecha novos pedidos sem apagar pedidos existentes. A rota de oposição/cancelamento de marketing é excepção intencional para permitir retirar consentimento mesmo depois da desactivação.

### Lacunas de integridade e histórico

1. Não há entidade de ciclo de vida com eventos de adesão, desactivação, reactivação, motivo, actor, origem (admin/pagamento/suporte), instante efectivo e versão contratual. Activity log geral de Empresa não substitui um ledger de entitlement com histórico completo.
2. `aderido_em` não é actualizado na reactivação; não há `desativado_em`, `reativado_em`, motivo nem actor na linha de adesão. O estado actual não permite reconstruir todos os períodos de acesso sem recorrer aos logs.
3. A desactivação manual e a confirmação de pagamento são caminhos diferentes que podem alterar serviços. A confirmação de pagamento aplica snapshot de serviços da subscrição, podendo reactivar/desactivar módulos sem uma transição explícita de contrato/versionamento; o risco de snapshot antigo repor módulos removidos já está documentado na auditoria de Subscrições.
4. Operações em fila, tokens de portal e downloads não têm política transversal de cancelamento/revalidação. Não se deve cancelar cegamente trabalhos fiscais ou notificações legais; é necessária matriz por tipo de operação.
5. Não foi demonstrado teste integrado para dados/ficheiros de cada módulo após desactivar/reactivar, nem para pedidos/estoque/documentos mantidos e novamente acessíveis, nem para jobs/links já emitidos. A ausência nos testes inspeccionados não prova ausência total no repositório.

### Recomendações e prioridades

1. **P1 — entitlement efectivo em cada pedido:** todas as rotas, downloads e APIs de módulo devem verificar o serviço activo. Definir separadamente o comportamento de links externos/tokenizados e de operações já em fila.
2. **P1 — transições contratuais atómicas:** desactivação/reactivação originada por pagamento deve aplicar a versão contratual correcta e não um snapshot antigo; ligar cada transição a pagamento/contrato/actor/motivo e idempotência.
3. **P1 — matriz de operações pendentes:** classificar cada job como cancelar, deixar terminar, revalidar antes de enviar ou mover para revisão; preservar integridade fiscal e avisos legalmente obrigatórios. Incluir SAF-T, previews, Outbox, campanhas e lembretes.
4. **P2 — histórico append-only:** criar eventos de entitlement com tenant, serviço, estado anterior/novo, actor, motivo, origem, data efectiva e referência a contrato/pagamento. Manter `empresa_servicos` como estado actual e clarificar `aderido_em` (primeira adesão vs adesão actual); adicionar timestamps próprios se necessário.
5. **P2 — testes de ciclo de vida:** testar por módulo desactivar→bloquear novas operações→preservar dados→reactivar→recuperar acesso, incluindo anexos, downloads, tokens, filas, permissões e isolamento entre tenants.
6. **P2 — retenção e expurgo:** definir retenção por categoria (fiscal, operacional, áudio, imagens, notificações), legal hold, exportação do cliente e eliminação autorizada. A simples desactivação não deve apagar dados.

**Conclusão:** a operação de desactivar/reactivar é não destrutiva para as linhas de adesão e dados de negócio e tem testes básicos. O problema remanescente é a ausência de um histórico formal de entitlement e a semântica não uniforme de operações em curso, links e downloads. Não foi alterado código funcional nem executada a suite.


## Nova auditoria — ciclo de vida dos registos, arquivamento, eliminação e referências

### Padrões de retenção encontrados

- `Cliente`, `Produto` e `Fornecedor` do módulo Faturação usam `SoftDeletes` e `BelongsToTenant`. A eliminação normal é lógica e mantém a linha para referências históricas. `ProjetoMusical` e `SalaEstudio` também usam soft delete. A reactivação de registos soft-deleted depende de fluxos explícitos de restore; não foi localizado um fluxo geral de recuperação para todas estas entidades.
- `FaturaService` permite editar apenas rascunhos, sob lock e validação do tenant; a emissão torna o documento imutável. A eliminação remove apenas rascunhos e respectivas linhas. Testes `RascunhoFaturaTest` cobrem edição, recusa de edição/eliminação de emitidas e remoção de rascunho. Não foi executada a suite.
- Faturas emitidas preservam referências a produtos mesmo quando estes são soft-deleted: a emissão usa `Produto::withTrashed()` ao processar stock. Em `ProjetoMusical`, a relação com Cliente usa `withTrashed()` para manter legibilidade histórica de projectos/sessões após eliminação lógica do cliente. Isto é uma boa separação entre catálogo activo e histórico fiscal/operacional.
- `Pedido` do Atelier não usa SoftDeletes; a documentação do model descreve-o como registo operacional editável e mantém referências a fatura/recibos. A eliminação de dados pessoais do Atelier não elimina o pedido nem documentos fiscais.
- Armazéns são inactivados, não apagados, por `ArmazemService::alternarEstado()`. O serviço impede inactivar o armazém principal e bloqueia a inactivação quando há transferências em trânsito/parcialmente recebidas ou inventários em curso/a aguardar aprovação. A reactivação muda `ativo` para true. Não foi identificado neste fluxo um purge de histórico de movimentos/transferências.

### Eliminação selectiva de dados do cliente Atelier

- `atelier:eliminar-dados-cliente {empresa} {cliente}` é um comando operacional irreversível e explicitamente tenant-scoped. Mantém cliente, pedidos, faturas e recibos por retenção fiscal; elimina medidas, CRM/consentimento, fotos de pedidos, envios de campanhas e registos de Outbox associados.
- O comando bloqueia a linha do cliente, serializa com emissão de Outbox, bloqueia se notificações estiverem em processamento, cria bloqueio durável de notificações e valida prefixo/caminho antes de remover ficheiros. Mantém fotos ainda referenciadas por outros registos.
- A transacção da base de dados e a eliminação física dos ficheiros não são atómicas: os ficheiros são apagados depois do commit. Se a remoção no disco falhar, podem ficar órfãos; não foi localizado registo durável de falha nem reconciliador específico deste comando. A saída de consola é a evidência operacional imediata.
- O comando remove notificações Outbox seleccionadas, o que apaga também o histórico operacional dessas notificações. A política de retenção deve distinguir conteúdo pessoal a expurgar de metadados mínimos necessários para prova/auditoria. Não foi localizado teste dedicado para este comando; esta ausência na pesquisa não prova inexistência de cobertura indirecta.
- A reactivação de notificações exige comando separado `atelier:notificacoes-cliente-reativar` (pesquisa encontrou `ReativarNotificacoesClienteCommand`), pelo que o bloqueio é intencionalmente persistente até acção explícita.

### Isolamento e referências entre módulos

- Os models de negócio usam `BelongsToTenant` nos pontos inspeccionados; os serviços centrais usam consultas sem scopes apenas quando adicionam filtro explícito por `empresa_id` e/ou ID da entidade. Exemplo: FaturaService relê a fatura por empresa e ID sob lock; Pedido calcula saldo fiscal carregando a fatura com empresa correspondente e delega o saldo ao FaturaçãoGateway.
- Atelier Pedido referencia Cliente/Produto e documentos Faturação; Estúdio ProjetoMusical referencia Cliente/Produto, Faturas e Recibos e delega saldos ao FaturaçãoGateway. O modelo mantém as relações fiscais como referências, não replica o cálculo fiscal. O comportamento de Cliente soft-deleted foi explicitamente tratado em ProjetoMusical; outras relações podem continuar a usar o scope normal e exigir avaliação por ecrã/fluxo.
- A existência de FKs individuais não prova que todas as relações entre tabelas forcem a igualdade de `empresa_id` na base de dados. As validações dos serviços protegem os fluxos inspeccionados, mas faltam testes negativos completos para cada combinação de referências cruzadas (cliente, produto, série, documento fonte, armazém, utilizador e ficheiro). Não se conclui que exista exploração HTTP; é uma lacuna de defesa em profundidade.
- Armazém mantém validações explícitas de tenant e estados para operações de inactivação; a pesquisa não foi uma auditoria exaustiva de todas as rotas e escritas directas de todos os módulos.

### Riscos e prioridades

1. **P1 — eliminação de ficheiros após commit:** adicionar fila/outbox de limpeza ou registo persistente de cada caminho e estado, com retries e reconciliação; evitar que falhas de storage deixem órfãos invisíveis. Aplicar também a uploads de Estúdio e evidências Faturação.
2. **P1 — integridade de referências cross-tenant:** inventariar FKs/pivots de Atelier↔Faturação, Estúdio↔Faturação e Armazém; validar empresa em cada serviço e, onde viável, adicionar constraints compostas/triggers. Criar testes negativos para referências de outra empresa.
3. **P1 — documentos fiscais:** manter a regra de que apenas rascunhos podem ser apagados; documentos emitidos corrigem-se por documentos rectificativos. Não introduzir cascade/purge sobre documentos emitidos, linhas, séries ou snapshots.
4. **P2 — recuperação de soft deletes:** definir quem pode restaurar Cliente/Produto/Fornecedor/Projecto/Sala, verificar colisões de códigos e estado comercial, e registar actor/motivo. Testar que relações históricas permanecem legíveis.
5. **P2 — expurgo de dados pessoais:** rever comando Atelier com política de retenção de auditoria Outbox, prova de consentimento e notificações; persistir resultado/falhas de remoção física e oferecer relatório de conclusão por empresa/cliente.
6. **P2 — matriz de ciclo de vida:** documentar para cada entidade se é apagada, soft-deleted, inactivada, imutável ou arquivada, e que acontece a anexos, pivots, jobs e documentos relacionados.

**Conclusão:** foram encontrados bons controlos em documentos fiscais emitidos, soft deletes de entidades de referência, inactivação de armazéns com operações pendentes e eliminação selectiva do Atelier. As lacunas principais são a não atomicidade BD/ficheiros, recuperação pouco uniforme, retenção de evidência de notificações e a necessidade de reforçar/testar relações compostas entre tenants. Nenhuma alteração funcional foi feita; testes não executados.



## Nova auditoria — integridade relacional e referências entre tenants

### Protecções fortes já existentes

- Trait BelongsToTenant aplica TenantScope, força empresa_id do tenant no create, impede alteração do tenant original em update e verifica propriedade no delete. Em bypass/console sem tenant, o comportamento de escrita depende de core.tenant.escritas_sem_contexto (permitir/avisar/bloquear); por isso os caminhos internos têm de usar bypass explícito e filtros por empresa.
- Armazém tem protecção de base de dados mais completa: FKs compostas empresa+ID ligam transferências a armazéns, linhas a transferência e produto, recepções a transferência, linhas de recepção a recepção/linha, inventários a armazém, linhas a inventário/produto, contagens à linha do mesmo inventário, e saldos/movimentos/mínimos a armazém e produto da mesma empresa.
- Migrations do Armazém executam validação de dados preexistentes antes de criar as constraints. Testes ArmazemTransferenciaTenantIntegridadeTest, ArmazemTransferenciaRececaoIntegridadeTest e ArmazemStockTenantIntegridadeTest tentam inserir associações inválidas directamente na BD e esperam rejeição por FK. Testes localizados, não executados.
- Core concessões de permissões usa FK composta (empresa_id, utilizador_id) para destinatário, concedente e revogador, impedindo associação cross-tenant. Esta protecção foi introduzida em migration específica e tem testes de integridade.

### Relações inter-módulo com FK simples

- atelier_pedidos tem empresa_id e FKs individuais para clientes, atelier_medidas, users, recibos e faturas. Não foi encontrada FK composta a exigir que cliente/medida/responsável/documentos tenham a mesma empresa do pedido. Os serviços e FormRequests inspeccionados validam referências no tenant em fluxos normais, mas a BD isoladamente não garante essa igualdade.
- atelier_clientes_crm tem FK simples para empresa e cliente; cliente_id é unique global, mas não existe constraint composta empresa+cliente. O model tem BelongsToTenant; o comando de exportação/eliminação filtra ambos os IDs. A consistência depende da aplicação.
- projetos_musicais tem empresa_id e FK simples para Cliente, Produtor e Engenheiro. sessoes_estudio tem FK simples para empresa, Sala, Cliente, Projecto e Engenheiro. Não foram encontradas FKs compostas que garantam correspondência de empresa entre sessão, sala, cliente e projecto. O serviço/controladores inspeccionados validam tenant em caminhos normais, mas não há garantia relacional completa contra escrita directa ou novo caller interno.
- faturas tem FKs individuais para empresa, série e cliente; a unique (serie_id, numero_sequencial) protege numeração, mas não força que série e cliente pertençam à mesma empresa da factura. Os serviços centrais verificam empresa/cliente e série nos fluxos auditados; a base de dados não oferece a mesma defesa composta identificada no Armazém.
- Relações de Estúdio com Faturas/Recibos usam pivots próprios (projeto_musical_fatura, projeto_musical_recibo). Não foi encontrada prova de FK composta que imponha que ambos os lados pertençam à mesma empresa. FaturacaoEstudioService valida invoice/project/company antes de associar e emitir; faltam constraints/testes negativos equivalentes ao Armazém.
- Modelos sem empresa_id como FaturaLinha, CampanhaEnvio e MarcadorAudio declaram pertencer exclusivamente ao pai. Essa opção é válida se as FKs e os caminhos de escrita garantirem a cadeia de propriedade. Para pivots e filhos, é importante validar não só a empresa mas também que o pai secundário pertence ao mesmo agregado/transferência/projecto.

### Riscos concretos e interpretação

1. A diferença principal é defesa em profundidade: Armazém e concessões Core impedem directamente na BD várias associações cross-tenant; Atelier, Estúdio e algumas relações Faturação dependem mais de validação em serviços. Isto não demonstra vulnerabilidade HTTP nos fluxos actuais, mas deixa maior risco para escrita directa, jobs, importações, comandos e futuros consumidores.
2. Uma FK simples confirma que o registo referenciado existe, não que pertence à mesma empresa. Global scopes não são aplicados a SQL directo, withoutGlobalScopes(), Query Builder, migrations ou relações carregadas sem contexto.
3. Soft delete não resolve propriedade: um cliente eliminado logicamente pode continuar ligado a histórico, o que é intencional; mas o acesso e a edição têm de distinguir histórico de entidade activa.
4. FKs com cascade em empresa_id podem remover filhos num hard delete de Empresa; algumas FKs fiscais foram endurecidas para RESTRICT apenas em MySQL, conforme auditoria anterior. Não executar hard delete nem alterar cascades sem matriz de retenção e compatibilidade por driver.
5. As migrations de Atelier/Estúdio/Faturação foram encontradas com constraints individuais; a pesquisa por FKs compostas nestes módulos não devolveu resultados. Isto é uma conclusão do código pesquisado, não prova de ausência em todas as migrations posteriores ou triggers.

### Recomendações

1. P1 — inventário completo de relações: gerar matriz tabela-filho → tabela-pai com colunas FK, empresa_id, acção onDelete, driver e validação de serviço. Cobrir migrations históricas e posteriores, não apenas migration inicial.
2. P1 — testes negativos cross-tenant: inserir directamente registos com cliente, produto, série, utilizador, sala, projecto, factura/recibo e pivot de outra empresa; exigir rejeição pela BD onde se introduzir constraint e pelo serviço onde não for tecnicamente possível.
3. P1 — constraints compostas selectivas: priorizar relações estáveis e críticas (Atelier Pedido→Cliente/Medida/Fatura/Recibo; Estúdio Sessão→Sala/Cliente/Projecto; Projecto→Cliente; Fatura→Série/Cliente; pivots Projeto↔Fatura/Recibo). Antes de migration, validar dados existentes e planear índices únicos (empresa_id,id); evitar alterar tabelas fiscais emitidas sem revisão de compatibilidade.
4. P1 — validar ownership nos serviços e jobs: nunca confiar apenas no ID recebido; resolver cada entidade por empresa_id e validar pais secundários no mesmo agregado. Em jobs, guardar empresa e IDs, revalidar relação antes de executar.
5. P2 — compatibilidade SQLite/MySQL: confirmar que constraints/triggers equivalentes são aplicadas em ambos os drivers usados em testes e produção; migrations com comportamento diferente devem declarar essa diferença e ter verificação explícita.
6. P2 — monitorização de dados legados: antes de activar constraints, executar consultas de detecção e produzir relatório por tabela/IDs sem expor dados pessoais; corrigir manualmente com trilho de auditoria, nunca reatribuir automaticamente empresa.

Conclusão: isolamento por scope e validação de serviços está presente, e Armazém/Core demonstram um padrão forte de FKs compostas. Nas relações Atelier/Estúdio/Faturação inspeccionadas, há FKs simples que não garantem correspondência de empresa na própria BD. Prioridade é fechar a diferença com inventário, testes negativos e constraints compostas selectivas, sem alterar documentos fiscais históricos. Nenhuma alteração funcional foi feita; testes não executados.



## Nova auditoria — importações, exportações, processamento em lote e jobs

### Exportações e consultas em lote verificadas

- Não foram encontrados, na pesquisa por símbolos e dependências, fluxos activos de importação Excel/CSV (Excel::import, WithHeadingRow, fgetcsv ou Maatwebsite Excel). Isto não prova inexistência de qualquer importador artesanal; o inventário foi feito por pesquisa estática.
- ArmazemStockRelatorioController filtra explicitamente empresa_id em saldos, armazéns, produtos e movimentos. Os joins de saldos incluem empresa_id nas condições de minimos e filtram empresa em cada tabela. Paginação de saldos/movimentos e limites de pesquisa; não depende só do TenantScope.
- O endpoint de guardar mínimo valida armazém e produto no tenant autenticado antes do upsert; escreve empresa_id e IDs já resolvidos. As constraints compostas do Armazém fornecem defesa adicional.
- ExportarDadosClienteCommand (CLI) exige empresa e cliente como argumentos e primeiro confirma cliente por ambos os IDs. Pedidos, campanhas, CRM, medidas, provas, envios e Outbox são filtrados por empresa/cliente ou por IDs derivados desses registos; notificações e tentativas usam withoutGlobalScopes com filtro explícito empresa_id. DadosNotificacaoCliente percorre Outbox em blocos de 200, sempre por empresa, e relaciona cliente por cliente_id/payload ou IDs de provas/campanhas scoped.
- A exportação de dados pessoais escreve JSON completo em stdout. É uma ferramenta CLI intencional sem autenticação HTTP; o controlo de acesso depende de permissões do sistema operativo/terminal e do operador. O JSON inclui contactos, conteúdo de mensagens, erros e metadados de tentativas. Não foi encontrado registo de auditoria do operador nem opção de destino privado/retensão no próprio comando. **P1 operacional/privacidade:** proteger execução, redireccionamento, permissões, armazenamento e eliminação do ficheiro exportado; registar operador, motivo, empresa/cliente, data e resultado sem copiar o conteúdo pessoal para logs.
- Exportação SAF-T: controller deriva empresa do utilizador autenticado e não aceita empresa_id do pedido; job recebe Empresa e período, usa chave única por empresa/período. SafTExportService declara e aplica filtros explícitos empresa_id em queries que ignoram TenantScope; XML e metadados ficam em caminho por empresa. Download valida nome, pasta da empresa, estado validado e referência XSD no metadata. Esta cadeia reduz risco de cruzamento entre tenants.
- GerarSafTJob não volta a verificar adesão do módulo/subscrição depois de entrar na fila. Isto pode ser aceitável para um pedido fiscal já autorizado, mas a política de trabalhos em voo tem de ser explícita; o download posterior continua protegido por autenticação/tenant e valida metadata. Não classificar como falha de isolamento.
- CampanhaMarketingReconciliador usa joins por IDs de campanha/canal/Outbox e, antes de processar, carrega Outbox com empresa_id derivado da campanha. Este é um controlo importante contra associação cruzada. A consulta inicial não filtra empresa (reconciliação global), mas só selecciona IDs e a segunda leitura valida empresa; rever atomicidade/concorrência e integridade das FKs em testes.
- GerarPreviewAudioJob recebe versaoId e empresaId, limpa tenant e procura VersaoAudio por ambos antes de gerar preview. É um padrão correcto de job multi-tenant. O job não revalida módulo/subscrição, conforme auditoria anterior; decidir política de processamento já despachado.
- Pesquisas a withoutGlobalScopes encontraram uso recorrente com filtro explícito empresa_id em serviços fiscais, stock, notificações e comandos. O bypass por si só não constitui falha; o risco aparece se faltar filtro, se IDs secundários não forem validados ou se o tenant derivado não for confiável.

### Recomendações

1. P1 — exportação de dados pessoais: definir autorização operacional, registo de auditoria do operador, destino privado, encriptação, permissões restritas, prazo de retenção e eliminação verificável do JSON. Evitar stdout em terminais/logs partilhados e nunca registar payload/contactos.
2. P1 — matriz de jobs em voo: decidir para cada job se deve terminar, cancelar ou revalidar adesão/subscrição/consentimento quando o serviço ou tenant é suspenso depois do dispatch. Aplicar a mesma política a SAF-T, previews, notificações e campanhas, preservando obrigações legais.
3. P1 — testes de exportação cross-tenant: criar duas empresas com IDs de cliente/pedido/prova/campanha/Outbox e garantir que a exportação de uma não inclui qualquer registo da outra; testar argumentos inexistentes e combinações cruzadas.
4. P2 — reconciliação de campanhas: teste concorrente e integridade da relação campanha→empresa→Outbox, incluindo Outbox removida ou associada indevidamente; não confiar apenas em joins por ID.
5. P2 — inventário de importações: confirmar manualmente no repositório/terminal se há scripts de importação fora dos padrões pesquisados. Se forem adicionados, exigir empresa explícita, validação de cada referência, limite de linhas/tamanho, transacção/chunk, relatório de rejeições sem dados sensíveis e idempotência.
6. P2 — cobertura de jobs: testes com tenant A/B, worker sem contexto, reexecução, registo removido e serviço desactivado; confirmar que o job não carrega entidades secundárias de outro tenant.

**Conclusão:** os fluxos de exportação SAF-T, relatório de stock, preview de áudio e exportação Atelier inspeccionados têm filtros de empresa explícitos e não revelaram mistura cross-tenant. A lacuna mais concreta é operacional: a exportação CLI de dados pessoais produz JSON sensível em stdout sem evidência de auditoria/destino seguro no próprio comando. Não foram encontradas importações Excel/CSV por pesquisa estática. Nenhuma alteração funcional foi feita; testes não executados.


## Nova auditoria — eliminação de dados, restauro e falhas de filesystem (30/12/2026)

A revisão de `CicloDeVidaEmpresaService`, comandos, controlador de gestão da plataforma, `PlatformAuditLogger`, serviço de sessões e testes confirmou que a eliminação lógica de empresa bloqueia a linha, preserva dados, revoga tokens Sanctum e remove sessões web quando o driver é database. O restauro é idempotente e remove apenas `deleted_at`; utilizadores voltam a poder autenticar-se, mas credenciais revogadas não são restauradas. `CicloDeVidaEmpresaTest` cobre preservação, idempotência, bloqueio de login/tenant, isolamento entre empresas e login após restauro. Testes localizados, não executados nesta ronda.

A interface global de plataforma regista eliminação/restauro através de `PlatformAuditLogger`, que exige superadministrador autenticado e persiste actor. Os comandos CLI chamam o serviço directamente; este escreve apenas Log warning com empresa_id, sem actor/motivo/aprovação. A auditoria é, portanto, diferente conforme a via de execução. O restauro não tem preflight visível que valide pagamentos/subscrição, módulos, jobs pendentes, estado fiscal, storage e contactos; convites pendentes podem voltar a ser válidos conforme documentação existente. Criar checklist de recuperação e decisão de política para convites.

No Atelier, `atelier:eliminar-dados-cliente` serializa com o cliente/Outbox, aborta se há notificações em processamento, apaga dados da BD na transacção e tenta apagar ficheiros depois do commit. A configuração dos discos local/public usa `throw=false` e `report=false`, e o comando não verifica o booleano de `Storage::delete()`; uma falha pode não lançar excepção e a operação ainda terminar com mensagem de sucesso. Não há estado persistido de remoção pendente nem reconciliador localizado. O prefixo legado `atelier/pedidos/` é aceite para além do prefixo por empresa; traversal e caminhos absolutos são bloqueados e ficheiros ainda referenciados são preservados, mas a regra genérica deve ser reduzida após inventário de ownership.

Corrige-se a nota anterior sobre testes: foram localizados testes dedicados do comando em `CorrecoesAuditoria2Test` e `DadosNotificacaoClienteTest`, incluindo sucesso, isolamento entre empresas, Outbox em processamento, remoção de Outbox/tentativas e preservação de cliente/pedido. Não foi localizada cobertura para falha/retorno false do filesystem, retries, reconciliador, checksum depois de falha ou auditoria de execução CLI. Os testes não foram executados nesta ronda.

O comando `atelier:exportar-dados-cliente` valida empresa+cliente e filtra relações, mas escreve JSON integral em stdout, incluindo destinatários, conteúdo, respostas/erros de fornecedores e histórico de tentativas. Não oferece destino privado, cifragem, retenção ou registo de actor/motivo. Não foi demonstrada exposição pública; é risco operacional de privacidade e controlo de exportação.

**Prioridades:** P1 para resultado de delete verificável e reconciliação durável; restrição de caminhos legados; auditoria de CLI; preflight de restauro; protecção da exportação pessoal. P2 para testes de falha do storage, drivers de sessão e política de convites após restauro. Nenhum comando destrutivo foi executado, nenhum teste foi executado e nenhum código funcional foi alterado nesta auditoria.


## Backup, restauro e recuperação de desastre — auditoria de 30/12/2026

A leitura de `docs/deploy-producao.md` confirmou que o guia exige backup consistente antes de migrations, backup conjunto da base de dados, ficheiros privados e ficheiros legados necessários, cifragem, cópia separada do ambiente de produção e teste de restauração completa incluindo acesso aos ficheiros. O guia exige APP_KEY forte, persistente e protegida, com backup; valores cifrados dependem dela. Rotação não deve ser rotina e requer plano, APP_PREVIOUS_KEYS e validação.

`docs/operacao-core-07.md` tem procedimento específico para fotos Atelier: backup da BD e discos privado/legado, inventário de IDs/empresa/caminhos/disco/checksum, validação de namespaces e caminhos partilhados, migração, verificação de checksum e limpeza apenas depois de simulação, aprovação e backup restaurável. Confirma também que PedidoFoto fixa disco local; S3 genérico não migra fotografias. Multi-instância requer volume privado partilhado ou alteração explícita testada. Antes de workers/scheduler, jobs e Outbox devem ser classificados.

**Limite de evidência:** estes são requisitos e procedimentos documentados, não prova de backup executado. Na pesquisa estática de workflows/scripts consultados não foi localizada automação versionada de backup integral BD+storage, retenção/rotação, cópia off-site, cifragem executada, manifesto/checksum, alerta de falha ou rotina de restauro. Não há evidência de cópia real nem de exercício de restauro com RPO/RTO medidos. Também não foi demonstrada consistência temporal BD+ficheiros+chaves fiscais+APP_KEY/configuração; nem teste de recuperação de APP_KEY/APP_PREVIOUS_KEYS, dados cifrados, chaves privadas fiscais e arquivo público histórico. S3 configurado não prova utilização, migração, versionamento ou replicação.

Foram adicionados à âncora os itens BAK-01 a BAK-12: inventário de dados persistentes; backup consistente; cifragem e segregação de credenciais; off-site/anti-ransomware/retenção; integridade e alertas; runbook de restauro; teste integral com RPO/RTO; recuperação APP_KEY; recuperação de chaves fiscais; política para filas/Outbox/webhooks; storage multi-instância; exercícios periódicos.

**Conclusão:** existem bons requisitos documentados, sobretudo para deployment e fotos Atelier, mas não existe prova operacional de backups funcionais ou restauro integral. Nenhum backup/restauro foi executado nesta auditoria; nenhum código funcional foi alterado.


## Migrations, actualizações e rollback — auditoria de 30/12/2026

Foi localizado `scripts/verificar-migracoes.sh`, concebido para MySQL: instalação limpa, triggers/FKs, rollback das migrations novas, reaplicação, upgrade a partir de `origin/main` e opção de upgrade com dump. O workflow actual executa testes SQLite e MySQL 8.4, mas não invoca este script. Assim, a CI não demonstra upgrade real de schema existente nem rollback/reaplicação. A própria homologação AGT mantém H8 como pendente.

**Risco operacional crítico:** o script começa com `php artisan migrate:fresh --force` na base configurada no `.env`. Embora avise que a base deve ser descartável, não valida ambiente/nome/host nem exige confirmação adicional. Executá-lo contra a base errada pode apagar dados. Não foi executado nesta auditoria.

A migration Armazém `2026_11_16_000001_unificar_saldo_legado_com_armazens` valida divergências antes de escrever e não tem rollback destrutivo, mas carrega todos os saldos, executa consultas repetidas por par empresa/produto e mantém arrays em memória. Precisa de paginação/agregação e ensaio de volume antes de tenants grandes.

A migration Atelier `2026_10_14_000002_atelier_mover_fotos_para_disco_privado` apaga o ficheiro público depois de confirmar apenas que o destino existe; não verifica retorno de `writeStream` nem checksum. É um risco potencial de aceitar cópia parcial e apagar origem. Não foi encontrada evidência de perda efectiva. A migration posterior de isolamento por empresa já usa checksum e preserva origem, constituindo um padrão melhor.

Algumas migrations são intencionalmente irreversíveis (`down()` vazio ou FKs RESTRICT mantidas). A recuperação deve usar forward-fix/restauro quando necessário, não rollback cego. As migrations de Armazém/Faturação que detectam inconsistências e abortam antes de criar constraints são uma salvaguarda positiva; não se deve contorná-las sem reconciliação auditada.

Foram adicionados à âncora MIG-01 a MIG-11: proteger o script destrutivo, executar validação MySQL em CI isolada, optimizar backfill de stock, validar checksum da migração antiga de fotos, definir forward-fix, controlar workers/escritas durante cutover, testar upgrade com dump anonimizado, testar triggers/rollback, falhar em drivers não suportados, planear schema changes grandes e reforçar a própria cobertura do script.

**Conclusão:** não declarar upgrades/rollback comprovados apenas porque os testes MySQL passam. Nenhum script, migration, rollback, dump ou alteração de dados foi executado nesta auditoria; nenhum código funcional foi alterado.


## Integridade referencial entre módulos e tenants — auditoria de 30/12/2026

A revisão das migrations e serviços confirma uma assimetria entre módulos. **Armazém** tem protecções fortes ao nível da base de dados: FKs compostas por `empresa_id` ligam armazéns, produtos, transferências, receções, inventários, saldos e movimentos; as migrations validam os dados antigos antes de aplicar constraints e abortam se detectarem cruzamentos. A receção parcial também obriga a que a linha pertença à mesma transferência da receção.

**Estúdio** protege a pivot projeto↔fatura com triggers INSERT/UPDATE em MySQL e SQLite. `FaturacaoEstudioService::registrarRecibo` valida que a fatura está associada ao projecto e pertence à mesma empresa antes de emitir/associar recibo.

**Faturação** valida fornecedor e produto por empresa ao criar compras, recarrega compra por empresa ao receber/pagar, e valida cliente/linhas por tenant na criação de faturas. Existe teste de fornecedor de outra empresa recusado. Porém, as migrations de compras usam FKs individuais e não constraints compostas que liguem empresa do pai à empresa da referência.

**Lacunas identificadas:** `compra_linhas` e `compra_pagamentos` não garantem ao nível DB que compra/produto e compra/pagamento pertencem à mesma empresa; `atelier_pedidos` liga empresa, cliente, medida, responsável e documentos por FKs individuais; projectos/sessões Estúdio ligam empresa a cliente, sala, projecto e utilizadores por FKs individuais; a pivot `projeto_musical_recibo` não tem a protecção de mesma empresa equivalente à pivot de faturas. Os fluxos normais inspeccionados aplicam validações, mas uma escrita directa ou novo caller pode contornar essas validações aplicacionais. Não há prova de exploração ou corrupção em produção.

Foram adicionados TEN-REL-01 a TEN-REL-09 à âncora: matriz de relações, constraints compostas em compras, Atelier e Estúdio, pivot de recibos, revisão global Faturação, testes negativos HTTP/serviço/DB, índices/compatibilidade e integridade dos actores.

Nenhum dado foi alterado e nenhum teste foi executado nesta etapa.


## Consistência financeira e reconciliação — auditoria de 30/12/2026

Compras: `CompraService` calcula valores em cêntimos, recebe stock numa transacção com chave determinística por compra/linha e regista pagamentos parciais/total com lock, saldo máximo e idempotência por empresa. Os testes encontrados cobrem recepção única, pagamentos parciais/totais, repetição e excesso. Porém, `compras.total`, `total_pago` e `estado_pagamento` são valores materializados; não foi localizada rotina que os compare com a soma das linhas e pagamentos. Compra recebida não tem fluxo de devolução/estorno inspeccionado. O registo de pagamento é interno e não prova liquidação bancária. Também não foi encontrada ligação fiscal SAF-T/AGT destas compras.

Faturação: `ReciboService::resumoDaFatura` calcula dinamicamente recebido, creditado, debitado e abatido em cêntimos; recibos bloqueiam sobrepagamento; NC/ND e abatimentos validam origem/cliente e usam locks. `FluxoFiscalIntegradoTest` verifica um ciclo FA/abatimento/FT/NC, mas explicita que FA e serializador SAF-T de Payments permanecem bloqueados. A emissão pública de recibo ainda não tem chave de idempotência de negócio; um retry após timeout pode gerar novo recibo se existir saldo disponível.

Stock: `ArmazemStockService` actualiza movimentos/saldos por armazém e também `stock_saldos` como projecção agregada. `StockService` mantém movimento legado em paralelo com movimento por armazém. Os fluxos são transaccionais, mas não foi localizada rotina para comparar/reconstruir saldos a partir dos movimentos nem comparar os livros legado e actual. Operações sem chave idempotente podem duplicar após retry.

Subscrições: pagamentos de gateway ainda não estão ligados a documento fiscal da Faturação central do operador SaaS. Não há reconciliação independente completa do estado remoto/liquidação nem fluxo de reembolso/chargeback; cancelar referência não é reembolsar valor liquidado.

Itens FIN-01 a FIN-11 foram adicionados à âncora: reconciliação de compras, stock, recibos, fiscalidade de compras, pagamentos SaaS, ProxyPay, idempotência, testes concorrentes e devoluções/estornos. Nenhum teste, comando de reconciliação ou alteração de dados foi executado nesta etapa.


## Dashboards, relatórios e filtros — auditoria de 30/12/2026

As consultas principais usam `TenantScope` fail-closed através de `BelongsToTenant` ou filtram explicitamente `empresa_id`. O painel Core não agrega dados para superadmin sem empresa. A listagem de faturas é tenant-scoped, paginada e limita a rascunhos quem não tem permissão de ver documentos; o Resource API não expõe hash/snapshot/NIF/contactos/observações. SAF-T deriva o tenant do utilizador e valida nome e metadata do ficheiro; relatório/exportação de stock filtra empresa em saldos, armazéns, produtos e movimentos.

Os KPIs têm semânticas diferentes: “Faturado este mês” soma facturas emitidas (bruto, não recebido nem líquido de NC); “Recebido em recibos” soma recibos emitidos (não prova liquidação bancária); pedidos em curso e sessões futuras são contagens operacionais. Stock baixo pode incluir produtos sem stock, pelo que os indicadores podem sobrepor-se.

Lacunas encontradas: o cartão de alertas do Armazém calcula total global da empresa e não acompanha o filtro de armazém/produto; botão “Nova fatura” é apresentado no painel a conta sem empresa, apesar de a rota exigir tenant; listagem de facturas não tem filtros por período; “recentes” usa ID e não deixa explícito se é data de criação ou emissão; limite de utilizadores do painel pode mostrar apenas snapshot sem fallback. Itens DASH-01 a DASH-09 foram adicionados à âncora.

Não foi demonstrada fuga entre tenants ou divergência em dados reais. Nenhum código funcional ou teste foi executado.


## Continuidade dos fluxos operacionais — auditoria de 30/12/2026

Inventários Armazém têm fluxo de contagem/submissão/aprovação segregado: diferenças exigem outro utilizador, histórico de recontagens é guardado, movimentos ficam bloqueados enquanto aguardam aprovação; rejeição regista motivo e não altera saldo. Transferências têm receção parcial com chave idempotente persistida no serviço. Contudo, a interface gera UUID novo a cada carregamento; após resposta perdida e reload, repetir a mesma receção pode ser aceite como nova operação e creditar stock novamente se ainda houver quantidade expedida. FLOW-01/02 P1.

A criação de transferência não captura algumas exceções de domínio do serviço, podendo devolver erro 500 em condições de corrida/estado inválido, ao contrário das ações posteriores. FLOW-03 P2.

Atelier bloqueia entrega sem FT emitida/saldo zero e bloqueia cancelamento com FT emitida. Se o pedido for cancelado após receber sinal, só mostra aviso para regularizar devolução/retenção com contabilidade; falta processo interno rastreável. FLOW-05 P1.

Estúdio bloqueia conflitos de agenda com lock por sala; check-in/out respeitam estado e antecedência. Se faturação falha após check-out, a sessão fica concluída e pode ser faturada depois, com mensagem explícita. Nenhum teste E2E foi executado neste ciclo. FLOW-01..07 adicionados ao plano mestre.

## Auditoria — UX de formulários e recuperação de validação
Na criação de pedido Atelier, o FormRequest valida os dados e o controlador usa o redirect normal do Laravel, mas a view pedidos/criar não apresenta $errors nem erros por campo; o utilizador pode não perceber porque a submissão falhou. Na criação de transferência Armazém, as linhas adicionais são montadas por template JavaScript e a view não reidrata old('linhas'); uma validação inválida pode fazer desaparecer produtos/quantidades adicionados, e a interface mostra apenas o primeiro erro. Também não são repostos todos os selects antigos. Formulários de fatura e recibo já apresentam erros e preservam dados, servindo de padrão. UX-01..UX-03 adicionados ao plano mestre. Auditoria estática; sem browser, testes ou alterações funcionais.
## Auditoria — ações visíveis sem permissão correspondente
Foi confirmada divergência entre interface e autorização de servidor: (1) Atelier mostra agendamento de provas a Costureira, embora o papel não tenha `atelier.provas.gerir` e a rota exija essa permissão; (2) Armazém mostra contagem/conclusão/cancelamento de inventário com base apenas no estado, embora cada rota exija permissão específica; (3) Estúdio permite ao Engenheiro abrir a lista de sessões por ter permissão técnica, mas a view mostra check-in/out, reagendamento e cancelamento, protegidos por permissões que o Engenheiro não recebe. O middleware continua a bloquear os pedidos; não foi identificado bypass. UX-04..UX-06 adicionados ao plano mestre. Auditoria estática, sem browser, testes ou alterações funcionais.

## Auditoria — recuperação de erros e continuidade após falha
A leitura dos controladores/serviços confirmou um padrão positivo no Estúdio: conflitos de agenda e estados inválidos são convertidos em mensagens de erro; o check-out fica concluído mesmo quando a emissão da factura falha, permitindo retomar a cobrança depois pela acção «Faturar». Faturação também captura erros de domínio, assinatura e falhas inesperadas nos controladores de faturas/recibos, preservando os dados do formulário de recibo e protegendo o saldo com lock da factura.

Foi confirmada a lacuna FLOW-03 no Armazém: `ArmazemTransferenciaController::store()` chama `ArmazemTransferenciaService::criar()` sem capturar `DomainException`/`InvalidArgumentException`. O serviço revalida sob lock armazéns/produtos e pode rejeitar a operação se o estado mudar entre validação HTTP e gravação; nesse cenário o utilizador pode receber 500 em vez de uma mensagem recuperável. A acção de criação deve tratar as excepções esperadas e preservar input, mantendo excepções inesperadas visíveis no log. Teste HTTP deve provar rollback integral. Nenhum teste ou corrida foi executado e nenhum código funcional foi alterado.
