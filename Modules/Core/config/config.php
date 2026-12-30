<?php

// Ficheiro de configuração do módulo Core.
// Após a instalação, publica este ficheiro para config/core.php caso precises
// de o sobrepor sem editar o módulo diretamente.

return [

    /*
    |--------------------------------------------------------------------------
    | Nome do módulo
    |--------------------------------------------------------------------------
    */
    'name' => 'Core',

    /*
    |--------------------------------------------------------------------------
    | Período de tolerância (Grace Period)
    |--------------------------------------------------------------------------
    |
    | Número de dias após a expiração da subscrição durante os quais a empresa
    | ainda consegue aceder aos dados para consulta, mas fica impedida de
    | emitir novas faturas (ver Empresa::podeEmitirFaturas()). Recomendado
    | entre 3 e 5 dias.
    |
    */
    'periodo_tolerancia_dias' => (int) env('CORE_PERIODO_TOLERANCIA_DIAS', 5),

    /*
    |--------------------------------------------------------------------------
    | Duração do período experimental (trial)
    |--------------------------------------------------------------------------
    |
    | Dias de acesso completo a partir do registo. Terminado o trial, a rotina
    | diária (módulo Subscrições) põe a empresa em período de tolerância e,
    | depois, bloqueia-a. 0 = trial sem fim (comportamento antigo).
    |
    */
    'trial_dias' => (int) env('CORE_TRIAL_DIAS', 14),

    /*
    |--------------------------------------------------------------------------
    | Guard de autenticação usado pelo módulo
    |--------------------------------------------------------------------------
    */
    'guard' => env('CORE_AUTH_GUARD', 'web'),

    /*
    |--------------------------------------------------------------------------
    | Multi-tenancy — escritas sem contexto de empresa
    |--------------------------------------------------------------------------
    |
    | O que fazer quando um model com BelongsToTenant é criado, atualizado ou
    | eliminado sem tenant identificado E fora de um bypass explícito
    | (TenantManager::semTenant()):
    |
    |   permitir — comportamento antigo (silencioso). Por omissão nos testes.
    |   avisar   — regista um aviso com o model e a operação. Por omissão fora
    |              de testes: serve para descobrir fluxos que escrevem sem contexto.
    |   bloquear — lança LogicException (fail-closed). Usar em produção depois
    |              de uma fase em 'avisar' sem avisos legítimos nos logs.
    |
    */
    'tenant' => [
        'escritas_sem_contexto' => env(
            'CORE_TENANT_ESCRITAS_SEM_CONTEXTO',
            env('APP_ENV') === 'testing' ? 'permitir' : 'avisar'
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Autenticação
    |--------------------------------------------------------------------------
    |
    | exigir_email_verificado — quando true, o middleware 'tenant' (usado por
    | todas as rotas de negócio de todos os módulos) só deixa passar contas com
    | o e-mail verificado. Desligado por omissão para não bloquear contas
    | existentes. Ligar só depois de confirmar que o envio de e-mail funciona.
    |
    */
    'auth' => [
        'exigir_email_verificado' => (bool) env('CORE_EXIGIR_EMAIL_VERIFICADO', false),
        // Mínimo de caracteres para palavras-passe novas (mínimo absoluto: 8).
        'password_min' => max(8, (int) env('CORE_PASSWORD_MIN', 12)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tokens API
    |--------------------------------------------------------------------------
    */
    'api_tokens' => [
        'expiration_days' => max(1, min(365, (int) env('CORE_API_TOKEN_EXPIRATION_DAYS', 30))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Segurança HTTP
    |--------------------------------------------------------------------------
    |
    | cabecalhos — cabeçalhos de segurança básicos em todas as respostas web.
    | csp_modo — off, report-only ou enforce. O Core e a página pública inicio
    | seguem o modo global. Todas as restantes rotas web HTML ficam em
    | Report-Only, incluindo módulos existentes e futuros, mesmo quando o modo
    | global é enforce. A opção off desliga a CSP em todas as rotas.
    | Monitorizar os relatórios CSP antes de promover qualquer rota para enforce.
    |
    */
    'seguranca' => [
        'cabecalhos' => (bool) env('CORE_CABECALHOS_SEGURANCA', true),
        'csp_modo' => env('CORE_CSP_MODO', 'report-only'),
        // Impede comandos de migração destrutivos em produção, incluindo rollback.
        'proibir_comandos_destrutivos' => (bool) env('CORE_PROIBIR_COMANDOS_DESTRUTIVOS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Manutenção agendada
    |--------------------------------------------------------------------------
    |
    | Retenção de jobs falhados em horas (0 = não limpar automaticamente).
    | A limpeza do histórico de auditoria não é agendada.
    |
    */
    'manutencao' => [
        'jobs_falhados_horas' => max(0, (int) env('CORE_JOBS_FALHADOS_RETENCAO_HORAS', 720)),
    ],
];
