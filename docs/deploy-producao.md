# Preparação e validação para produção

Este guia é a lista de aceitação operacional da plataforma. **Não é uma autorização para
ativar faturação real, processar filas existentes ou executar migrações num ambiente
com dados reais.** A entrada em produção só deve acontecer depois de cada item aplicável
ser comprovado em homologação e no ambiente de destino.

O ficheiro `.env.example` é para desenvolvimento local. Não o copies diretamente para
produção: contém SQLite, `APP_DEBUG=true`, sessão sem cifragem e correio em modo `log`.

## 1. Runtime e configuração da aplicação

- [ ] Usar PHP 8.4 ou superior e confirmar extensões/dependências com
      `composer check-platform-reqs`.
- [ ] Definir `APP_ENV=production`, `APP_DEBUG=false` e `APP_URL=https://DOMINIO-REAL`.
- [ ] Definir `APP_KEY` forte, privada e persistente. Não gerar uma chave nova em cada
      deploy. Guardar backup protegido da chave; valores cifrados existentes dependem dela.
- [ ] Definir `APP_TIMEZONE=Africa/Luanda` e `APP_LOCALE=pt`.
- [ ] Manter credenciais fora do Git, de scripts versionados e de logs.
- [ ] Definir uma política de logs com rotação, retenção e acesso restrito.

## 2. Base de dados

- [ ] Usar MySQL/MariaDB numa versão compatível com a versão exercitada no CI; não usar
      SQLite em produção.
- [ ] Criar base de dados e utilizador exclusivos da aplicação, com privilégios mínimos.
- [ ] Restringir o acesso à rede e usar TLS quando suportado pelo fornecedor. A configuração
      MySQL aceita `MYSQL_ATTR_SSL_CA` para a CA do servidor.
- [ ] Confirmar charset/collation `utf8mb4`, modo SQL estrito e relógios sincronizados.
- [ ] Fazer backup consistente antes das migrations e testar a restauração num ambiente
      isolado.
- [ ] Nunca executar `migrate:fresh`, `db:wipe` ou seeders de demonstração em produção.

## 3. Sessões, cache e tokens

- [ ] Usar `SESSION_DRIVER=database` (ou backend partilhado validado), tabela de sessões
      criada e `SESSION_ENCRYPT=true`.
- [ ] Em HTTPS, definir `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true` e
      `SESSION_SAME_SITE=lax`. Definir domínio/path apenas quando a arquitetura o exigir.
- [ ] Usar `CACHE_STORE=database` ou Redis partilhado. Em várias instâncias, todas têm de
      usar o mesmo backend de cache/locks. Não usar `file` ou `array` para locks distribuídos.
- [ ] Definir prefixos de cache próprios quando o backend for partilhado com outras aplicações.
- [ ] Manter o prefixo Sanctum `saas1_` e definir uma política de expiração de tokens.
      `CORE_API_TOKEN_EXPIRATION_DAYS` controla a validade dos tokens novos.
- [ ] Não alterar `APP_KEY` como operação de rotina. Uma rotação exige plano próprio,
      backup, janela de manutenção, `APP_PREVIOUS_KEYS` e validação da recifragem.

## 4. Filas e scheduler

- [ ] Usar `QUEUE_CONNECTION=database` ou Redis gerido e partilhado.
- [ ] Manter `DB_QUEUE_RETRY_AFTER=960` ou valor superior ao maior timeout dos jobs.
      O maior timeout conhecido é 900 segundos.
- [ ] Executar workers persistentes sob Supervisor/systemd ou serviço equivalente, com
      `--timeout=900`, política de tentativas, reinício e limites de tempo/memória adequados.
- [ ] Configurar o cron `* * * * * php artisan schedule:run` em apenas uma execução lógica
      por ambiente. Em várias instâncias, confirmar cache partilhada para `onOneServer` e locks.
- [ ] Antes do primeiro worker, classificar jobs, filas e Outbox pendentes: tipo, empresa,
      idempotência, efeito externo e destinatário. Não processar automaticamente jobs antigos
      sem essa revisão.
- [ ] Monitorizar jobs pendentes/falhados, duração, tentativas, Outbox e erros. Nunca registar
      payloads completos, tokens, contactos ou conteúdo privado.
- [ ] Reiniciar workers após deploy com `php artisan queue:restart`.

O procedimento de ativação controlada, fotos privadas e jobs pendentes está detalhado em
[CORE-07 — Operação e ativação controlada](operacao-core-07.md).

## 5. Ficheiros e backups

- [ ] Garantir que `storage/app/private` é persistente, privado e incluído nos backups.
- [ ] O Atelier fixa atualmente as fotografias privadas no disco `local`. Em várias
      instâncias, todas têm de aceder ao mesmo volume persistente. Configurar S3 em
      `FILESYSTEM_DISK` não migra automaticamente essas fotografias.
- [ ] Manter os ficheiros legados públicos necessários durante a migração/recuperação,
      sem expor a pasta privada por symlink ou servidor web.
- [ ] Fazer backup da base de dados, ficheiros privados e ficheiros legados necessários.
      Cifrar os backups e guardar uma cópia separada do ambiente de produção.
- [ ] Testar a restauração completa, incluindo acesso a ficheiros, não apenas a criação do backup.

## 6. HTTPS, proxies e políticas de segurança

- [ ] Servir toda a aplicação por HTTPS e redirecionar HTTP para HTTPS no proxy/servidor.
- [ ] Definir `TRUSTED_PROXIES` apenas com os IPs/CIDRs reais do proxy/load balancer.
      Nunca usar `*` em produção.
- [ ] Manter os cabeçalhos de segurança ativos. Não promover CSP de `Report-Only` para
      `enforce` sem rever relatórios reais e testar os fluxos de cada módulo no browser.
- [ ] Durante a observação em staging, executar fluxos reais de cada módulo com contas
      de teste e recolher os relatórios CSP no log da aplicação. O endpoint regista o evento
      como `Violação de Content Security Policy reportada pelo browser.`; consultar apenas
      o canal de logs autorizado (por exemplo, `storage/logs/laravel.log`, se esse for o
      destino configurado). Agrupar por `effective-directive`/`violated-directive`,
      `blocked-uri` e página, identificar recursos legítimos e corrigir a origem no código
      ou na política com a menor permissão possível. Não copiar payloads completos para
      tickets nem expor tokens, query strings, dados de clientes ou logs publicamente.
      Registar período, fluxos exercitados, ocorrências e decisão; ausência de relatórios
      só é evidência se os fluxos tiverem sido exercitados e a receção do endpoint confirmada.
- [ ] Manter `CORE_TENANT_ESCRITAS_SEM_CONTEXTO=avisar` durante a observação em staging.
      Rever todos os avisos e corrigir fluxos legítimos com contexto/bypass explícito antes
      de definir `bloquear`. Não mudar esta política sem evidência dos logs.
- [ ] Ativar `CORE_EXIGIR_EMAIL_VERIFICADO=true` apenas depois de validar entrega, reenvio
      e recuperação de e-mail.
- [ ] Confirmar que 2FA, recuperação administrativa, revogação de tokens e sessões foram
      testados com contas de homologação.

## 7. E-mail, pagamentos e integrações externas

- [ ] Substituir `MAIL_MAILER=log` por SMTP/fornecedor real, validar domínio e testar com
      endereços controlados.
- [ ] Configurar ProxyPay com endpoint, credenciais e entidade de produção fornecidos pelo
      gateway. Não usar a URL sandbox em produção.
- [ ] Configurar webhook ProxyPay apenas em HTTPS, com segredo forte e validação de assinatura
      ativa; confirmar idempotência e reconciliação de pagamentos.
- [ ] Manter WhatsApp/SMS bloqueados até validação técnica do fornecedor e autorização legal
      aplicável da APD para transferência internacional de dados.
- [ ] Não enviar mensagens reais durante ensaios. Usar sandbox e destinatários controlados.

## 8. Faturação e AGT — bloqueio independente

- [ ] Não ativar `FATURACAO_AGT_ATIVO=true` sem credenciais, séries, chaves e homologação
      exigidas pela AGT, com testes de ponta a ponta aprovados.
- [ ] Guardar chaves privadas fora do repositório, com permissões restritas e backup seguro.
      Confirmar a correspondência da chave e da versão antes de qualquer emissão real.
- [ ] Configurar XSD oficial SAF-T(AO), número de certificado e parâmetros fiscais apenas
      depois de confirmação formal dos valores e requisitos aplicáveis.
- [ ] Não remover os bloqueios fiscais existentes para contornar falta de certificação.
      A aprovação técnica dos testes não equivale a certificação do software pela AGT.

## 9. Sequência de deployment

Executar primeiro em staging, com backup e versão identificada. Adaptar os comandos ao
processo do fornecedor; não executar diretamente no ambiente real sem aprovação operacional.

```bash
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
npm ci
npm run build

php artisan down --retry=60
php artisan migrate --force
php artisan core:provisionar-servicos
php artisan config:cache
php artisan view:cache
php artisan queue:restart
php artisan up
```

Não executar `cache:clear` como rotina de deploy: o cache partilhado também pode guardar
locks e limitadores. Os comandos acima recriam os artefactos necessários sem limpar
indiscriminadamente o backend partilhado.

Depois do deploy:

- [ ] Confirmar `GET /up`, login, 2FA e recuperação.
- [ ] Confirmar que um utilizador de uma empresa não consulta dados de outra.
- [ ] Confirmar permissões provisionadas nas empresas existentes.
- [ ] Testar e-mail, pagamento e webhook em ambiente de homologação.
- [ ] Confirmar worker e scheduler sem processar filas não classificadas.
- [ ] Rever logs, relatórios CSP, jobs falhados e Outbox.
- [ ] Repetir teste de restauração e documentar responsável, janela e procedimento de rollback.

## 10. Critério de autorização para produção

A aplicação só pode ser considerada pronta quando todos os itens aplicáveis acima estiverem
comprovados no ambiente de destino. Permanecem dependentes do operador/fornecedor: infraestrutura,
domínio/TLS, credenciais, backup restaurável, entrega de e-mail, gateway, autorização APD,
homologação/certificação AGT e classificação dos dados/jobs existentes.

Os workflows CI validam o código nos ambientes automatizados; não validam estes serviços nem
a infraestrutura real.
