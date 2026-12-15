import { expect, test } from '@playwright/test';

const paginasPublicas = [
    { caminho: '/', titulo: 'Um só sistema para gerir o teu negócio' },
    { caminho: '/login', titulo: 'Iniciar sessão' },
    { caminho: '/registo', titulo: 'Regista a tua empresa' },
    { caminho: '/esqueci-palavra-passe', titulo: 'Recuperar palavra-passe' },
];

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => {
        window.__violacoesCsp = [];
        window.addEventListener('securitypolicyviolation', (evento) => {
            window.__violacoesCsp.push({
                directive: evento.effectiveDirective,
                blockedURI: evento.blockedURI,
                disposition: evento.disposition,
            });
        });
    });
});

for (const pagina of paginasPublicas) {
    test(`CSP não bloqueia recursos nem interações em ${pagina.caminho}`, async ({ page }) => {
        const resposta = await page.goto(pagina.caminho, { waitUntil: 'domcontentloaded' });

        expect(resposta, `A rota ${pagina.caminho} não devolveu uma resposta HTTP.`).not.toBeNull();
        expect(resposta.status(), `Estado HTTP inesperado em ${pagina.caminho}.`).toBe(200);
        await expect(page.getByRole('heading', { name: pagina.titulo })).toBeVisible();

        const cabecalhos = resposta.headers();
        const politica = cabecalhos['content-security-policy-report-only'];

        expect(politica).toContain("script-src 'nonce-");
        expect(politica).toContain("'strict-dynamic'");
        expect(politica).not.toContain("'unsafe-inline'");
        expect(politica).not.toContain("'unsafe-eval'");
        expect(cabecalhos['content-security-policy']).toBeUndefined();

        const scriptsSemNonce = await page.locator('script').evaluateAll((scripts) =>
            scripts.filter((script) => !script.hasAttribute('nonce')).map((script) => script.outerHTML)
        );
        expect(scriptsSemNonce, 'Todos os scripts emitidos pelo servidor devem ter nonce.').toEqual([]);

        await page.waitForTimeout(300);
        const violacoes = await page.evaluate(() => window.__violacoesCsp);
        expect(violacoes, `Violações CSP em ${pagina.caminho}: ${JSON.stringify(violacoes)}`).toEqual([]);
    });
}

test('o controlo de visibilidade da palavra-passe funciona no navegador', async ({ page }) => {
    await page.goto('/login');

    const palavraPasse = page.locator('#password');
    const alternar = page.locator('[data-core-password-toggle]');

    await expect(palavraPasse).toHaveAttribute('type', 'password');
    await alternar.click();
    await expect(palavraPasse).toHaveAttribute('type', 'text');
    await expect(alternar).toHaveAttribute('aria-pressed', 'true');
    await expect(alternar).toHaveText('Ocultar');

    await alternar.click();
    await expect(palavraPasse).toHaveAttribute('type', 'password');
    await expect(alternar).toHaveAttribute('aria-pressed', 'false');
    await expect(alternar).toHaveText('Mostrar');
});

test('a seleção de Atelier inclui Faturação automaticamente no registo', async ({ page }) => {
    await page.goto('/registo');

    const atelier = page.locator('[data-core-servico="atelier"]');
    const faturacao = page.locator('[data-core-servico="faturacao"]');

    await expect(faturacao).not.toBeChecked();
    await atelier.check();
    await expect(faturacao).toBeChecked();
    await expect(faturacao).toBeDisabled();
    await atelier.uncheck();
    await expect(faturacao).toBeEnabled();
    await expect(faturacao).toBeChecked();
});
