# Saas1 — Plataforma SaaS de Gestão Empresarial (Angola)

Plataforma modular e multiempresa para gestão operacional, faturação, subscrições e serviços verticais, orientada ao mercado angolano. A aplicação é desenvolvida em **Laravel 13 / PHP 8.4+**, com isolamento por empresa (*tenant*) e módulos independentes ligados por contratos e serviços partilhados.

> **Estado do produto:** o repositório contém módulos com diferentes níveis de implementação e validação. A presença de código ou testes não significa, por si só, que uma integração externa esteja homologada ou que o produto esteja autorizado para produção. Este README resume a plataforma; cada módulo e os documentos de auditoria são a fonte de detalhe.

## Índice

- [Módulos](#módulos)
- [Arquitetura e regras transversais](#arquitetura-e-regras-transversais)
- [Faturação e integração AGT](#faturação-e-integração-agt)
- [Tecnologias](#tecnologias)
- [Instalação para desenvolvimento](#instalação-para-desenvolvimento)
- [Executar a aplicação](#executar-a-aplicação)
- [Testes e integração contínua](#testes-e-integração-contínua)
- [Operação e preparação para produção](#operação-e-preparação-para-produção)
- [Documentação](#documentação)

## Módulos

| Módulo | Responsabilidade | Estado e documentação |
|---|---|---|
| **Core** | Empresas, multi-tenancy, autenticação, equipa, permissões, segurança, notificações e contratos comuns. | Base transversal implementada; inclui verificação de e-mail, convites, 2FA TOTP, tokens API e controlos de sessão. [README](Modules/Core/README.md) |
| **Subscrições** | Planos, serviços contratados, pagamentos, renovações e integração ProxyPay. | Fluxos e reconciliação implementados; credenciais, adesão comercial e validação com o gateway real dependem do ambiente. [README](Modules/Subscricoes/README.md) |
| **Faturação** | Clientes, artigos, documentos fiscais, recibos, numeração, assinaturas, pagamentos e exportação SAF-T. | Motor fiscal em evolução e sob auditoria; não declarar certificação ou homologação AGT. [README](Modules/Faturacao/README.md) |
| **Atelier** | Medidas, pedidos, provas, produção, equipa, CRM, campanhas, portal do cliente e portfólio. | Funcionalidades e testes presentes; canais WhatsApp/SMS e fluxos de adiantamento com AGT têm limitações documentadas. [README](Modules/Atelier/README.md) |
| **Estúdio de Música** | Artistas, projetos, faixas, salas, sessões, portal, áudio, faturação e marketing. | Funcionalidades e testes presentes; integrações externas e alguns fluxos fiscais dependem de validação real. [README](Modules/EstudioMusica/README.md) |
| **Armazém** | Gestão de armazéns, stock por localização, transferências, inventários e relatórios. | Implementação presente; reconciliação e validação operacional continuam obrigatórias antes de produção. [README](Modules/Armazem/README.md) |

O Core é a fundação comum. Os módulos de negócio não devem criar emissores fiscais, mecanismos de autenticação ou regras de isolamento paralelos.

## Arquitetura e regras transversais

### Multi-tenancy

- Os dados de negócio são isolados por empresa (`empresa_id`).
- O contexto da empresa é estabelecido pela camada Core.
- Os modelos abrangidos usam `BelongsToTenant` e `TenantScope`, com comportamento *fail-closed*: sem contexto válido, o acesso não deve revelar dados de outra empresa.
- A autorização deve ser verificada no servidor, não apenas escondendo elementos da interface.
- Em código novo, preferir os contratos públicos do Core em vez de depender de classes internas de outros módulos.

Referências: `Modules/Core/app/Scopes/`, `Modules/Core/app/Traits/` e `Modules/Core/README.md`.

### Serviços contratados e permissões

- Os serviços disponíveis são registados no enum `Modules\Core\Support\Servico`.
- A adesão por empresa é guardada em `empresa_servicos`.
- O middleware `servico:<nome>` protege as rotas dos serviços contratados.
- O menu e o painel apresentam apenas os serviços a que a empresa tem acesso.
- O Spatie Permission utiliza *teams* com `empresa_id`; papéis e permissões devem respeitar o contexto da empresa.
- O provisionamento por empresa é centralizado no Core e deve ser idempotente.

Desativar um serviço não significa apagar os dados desse módulo.

### Documentos e regras fiscais centralizados

A emissão de faturas, notas de crédito/débito e recibos pertence ao módulo Faturação. Atelier e Estúdio de Música devem consumir o contrato público `FaturacaoGateway` e os serviços centrais, sem duplicar numeração, cálculo fiscal, assinatura ou emissão.

## Faturação e integração AGT

A integração fiscal é uma área em auditoria contínua. É importante separar quatro estados diferentes:

1. **Implementação:** existe código para uma funcionalidade.
2. **Teste automatizado:** o comportamento foi exercitado nos cenários cobertos.
3. **Validação/homologação técnica:** o comportamento foi confirmado no ambiente e com os contratos oficiais aplicáveis.
4. **Certificação/autorização:** o software e a operação cumprem os requisitos formais aplicáveis da AGT.

Um estado não implica automaticamente o seguinte.

### Decisões e limites actuais

- A integração dos serviços fiscais da AGT segue o **Schema 2** como contrato de integração adoptado pelo projecto.
- O XSD SAF-T (AO) é um artefacto distinto do contrato da API. A versão de referência incluída no módulo deve ser identificada e validada pelo respectivo hash; não confundir a versão do XSD com a versão do serviço.
- O exportador SAF-T ainda não deve ser apresentado como integralmente conforme ou pronto para submissão real sem validação completa contra o XSD e os requisitos oficiais.
- A tabela de motivos de isenção/não sujeição, os arredondamentos e os cenários de rectificação devem permanecer condicionados à confirmação documental e aos ensaios de homologação.
- A alocação fiscal por linha dos recibos RG e a regularização de adiantamentos/abatimentos têm bloqueios de homologação. As flags correspondentes permanecem desactivadas por omissão no `.env.example`.
- O módulo não deve ser descrito como certificado pela AGT. A implementação técnica de numeração, hash, assinatura e imutabilidade não substitui os procedimentos formais exigidos.

Documentação de referência:
- [README do módulo Faturação](Modules/Faturacao/README.md)
- [Homologação AGT](docs/homologacao-agt.md)
- [Documentação de faturação](docs/faturacao/)
- [XSD e evidência técnica](Modules/Faturacao/resources/xsd/)

**Não activar faturação real nem flags de homologação apenas porque os testes automatizados passam.** Confirmar previamente os requisitos oficiais, credenciais, chaves, ambiente AGT, cenários fiscais e autorização aplicável.

## Tecnologias

| Camada | Tecnologia |
|---|---|
| Backend | PHP 8.4+, Laravel 13 |
| Arquitectura modular | nwidart/laravel-modules |
| Base de dados | MySQL; SQLite em memória para parte dos testes |
| Frontend | Blade, Tailwind CSS 4, Alpine.js e Vite |
| Autenticação/API | Laravel Sanctum |
| Papéis e permissões | spatie/laravel-permission, com *teams* por empresa |
| Auditoria | spatie/laravel-activitylog |
| Filas e cache predefinidos | Drivers database |
| Pagamentos de subscrição | ProxyPay |

Redis pode ser utilizado como infraestrutura partilhada quando configurado e validado, mas não é o backend predefinido do projecto. Horizon não deve ser considerado instalado ou operacional sem configuração específica.

## Instalação para desenvolvimento

### Requisitos

- PHP **8.4 ou superior** e extensões exigidas pelo Laravel/dependências.
- Composer.
- Node.js 22 e npm.
- MySQL 8.4 para reproduzir o ambiente de integração contínua; SQLite é utilizado em testes.
- Git.

### Preparar o ambiente

Na raiz do repositório:

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Configura o `.env` para o ambiente local. O ficheiro de exemplo usa SQLite, fila e cache em base de dados, correio em modo `log` e integração AGT desactivada. Para usar MySQL, configura `DB_CONNECTION`, host, base de dados, utilizador e palavra-passe antes de executar as migrations.

Instala e compila os recursos frontend:

```bash
npm ci
npm run build
```

Executa as migrations:

```bash
php artisan migrate
```

Para inicializar dados de desenvolvimento, consulta os seeders e os READMEs dos módulos. Não executar seeders de demonstração indiscriminadamente numa base de dados com dados reais.

> O `.env.example` é uma configuração de desenvolvimento, não um ficheiro pronto para produção. Não copiar os seus valores directamente para um servidor real.

## Executar a aplicação

Para desenvolvimento, podes usar os scripts Composer definidos no `composer.json`:

```bash
composer run dev
```

Este script inicia os processos de desenvolvimento definidos pelo projecto (servidor Laravel, worker de fila e Vite). Em alternativa, inicia cada processo separadamente:

```bash
php artisan serve
php artisan queue:work
npm run dev
```

O scheduler deve ser executado conforme as tarefas necessárias no ambiente. Antes de activar workers ou scheduler num ambiente com dados persistentes, seguir o procedimento operacional do CORE-07; não processar filas antigas sem classificar os jobs pendentes.

## Testes e integração contínua

Executar a suite:

```bash
php artisan test
```

A configuração PHPUnit inclui as suites `Unit`, `Feature` e `Modules`. Para filtrar testes por módulo ou cenário:

```bash
php artisan test --testsuite=Modules
php artisan test --filter=NomeDoTeste
```

O CI do GitHub Actions inclui, entre outras verificações:

- Instalação das dependências PHP e Node.
- Build dos recursos frontend.
- Validação do Composer.
- Evidência técnica do XSD/hash SAF-T.
- Pint nos ficheiros PHP alterados.
- Testes automatizados com SQLite.
- Testes em MySQL 8.4, incluindo cenários que dependem de locks, triggers e concorrência.

**Consultar sempre o resultado da execução CI do commit/branch em análise.** Um teste executado noutra branch ou num commit anterior não valida automaticamente o código actual.

## Operação e preparação para produção

A preparação para produção exige uma validação própria do ambiente de destino. Não basta executar `php artisan serve` ou obter CI verde.

Antes de produção, rever pelo menos:

- PHP e extensões compatíveis; `APP_ENV=production`, `APP_DEBUG=false` e HTTPS.
- `APP_KEY` persistente, credenciais protegidas e política de rotação de chaves.
- MySQL, backups consistentes e ensaio de restauração.
- Sessões seguras e cache/locks partilhados entre instâncias.
- Workers persistentes, scheduler, política de tentativas e monitorização.
- Storage privado persistente e acessível por todas as instâncias necessárias.
- Configuração real de e-mail, ProxyPay e outros fornecedores.
- Homologação e autorização fiscal independentes para a AGT.
- Revisão dos jobs, notificações e mensagens pendentes antes de activar processos automáticos.

Guias obrigatórios:
- [Preparação e validação para produção](docs/deploy-producao.md)
- [CORE-07 — operação e activação controlada](docs/operacao-core-07.md)
- [Gestão de chaves](docs/CHAVES.md)

## Documentação

| Documento | Conteúdo |
|---|---|
| [Core](Modules/Core/README.md) | Multi-tenancy, autenticação, segurança, permissões e contratos |
| [Subscrições](Modules/Subscricoes/README.md) | Planos, pagamentos, ProxyPay e reconciliação |
| [Faturação](Modules/Faturacao/README.md) | Documentos fiscais, assinatura, SAF-T e limites conhecidos |
| [Atelier](Modules/Atelier/README.md) | Produção, clientes, portal, CRM e notificações |
| [Estúdio de Música](Modules/EstudioMusica/README.md) | Projetos, salas, áudio, portal e faturação |
| [Armazém](Modules/Armazem/README.md) | Funcionalidades, regras de stock, rotas e verificações de produção |
| [Plano multi-armazém](Modules/Armazem/docs/PLANO-STOCK-MULTIARMAZEM.md) | Histórico de decisões e evolução do stock multi-armazém |
| [Auditoria AGT](docs/homologacao-agt.md) | Questões fiscais, evidências e homologação |
| [Auditorias de arquitectura e segurança](docs/) | Decisões, riscos e resultados de auditoria |
| [Preparação para produção](docs/deploy-producao.md) | Checklist de implantação e aceitação |
| [Operação CORE-07](docs/operacao-core-07.md) | Filas, Outbox, notificações e storage privado |
| [API](docs/api.md) | Referência da API |

## Princípio de manutenção deste README

Este documento deve descrever o estado verificável do repositório, não um plano antigo nem uma intenção futura. Sempre que uma funcionalidade mudar de estado, actualizar a documentação do módulo correspondente e rever esta visão geral. Não declarar uma funcionalidade concluída, testada, homologada ou pronta para produção sem evidência correspondente.
