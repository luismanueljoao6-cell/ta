import { expect, test } from '@playwright/test';

async function validarRespostaCsp(page, resposta) {
    expect(resposta).not.toBeNull();

    const cabecalhos = resposta.headers();
    const politica = cabecalhos['content-security-policy-report-only'];

    expect(politica).toBeTruthy();
    expect(cabecalhos['content-security-policy']).toBeUndefined();
    expect(politica).toContain("'strict-dynamic'");
    expect(politica).toContain("script-src 'nonce-");
    expect(politica).toContain("style-src 'self' 'nonce-");
    expect(politica).toContain('report-uri /api/csp-report');
    expect(cabecalhos['cache-control']).toContain('private');

    const correspondencia = politica.match(/script-src 'nonce-([^']+)' 'strict-dynamic'/);
    expect(correspondencia).not.toBeNull();

    const nonce = correspondencia[1];
    const scripts = await page.locator('script').evaluateAll((elementos) =>
        elementos.map((elemento) => elemento.nonce)
    );

    expect(scripts.length).toBeGreaterThan(0);
    expect(scripts.every((valor) => valor === nonce)).toBe(true);

    return nonce;
}

test('login e página pública recebem nonce CSP Report-Only válido', async ({ page }) => {
    await page.addInitScript(() => {
        window.__violacoesCsp = [];
        document.addEventListener('securitypolicyviolation', (evento) => {
            window.__violacoesCsp.push({
                diretiva: evento.violatedDirective,
                recurso: evento.blockedURI,
                disposicao: evento.disposition,
            });
        });
    });

    const respostaLogin = await page.goto('/login', { waitUntil: 'load' });
    const nonceLogin = await validarRespostaCsp(page, respostaLogin);
    expect(await page.evaluate(() => window.__violacoesCsp)).toEqual([]);

    const respostaPublica = await page.goto('/', { waitUntil: 'load' });
    const noncePublico = await validarRespostaCsp(page, respostaPublica);
    expect(await page.evaluate(() => window.__violacoesCsp)).toEqual([]);

    expect(noncePublico).not.toBe(nonceLogin);
});

test('sessão autenticada recebe nonce CSP no painel após login real', async ({ page }) => {
    const email = process.env.E2E_CSP_EMAIL;
    const password = process.env.E2E_CSP_PASSWORD;

    expect(email).toBeTruthy();
    expect(password).toBeTruthy();

    await page.addInitScript(() => {
        window.__violacoesCsp = [];
        document.addEventListener('securitypolicyviolation', (evento) => {
            window.__violacoesCsp.push({
                diretiva: evento.violatedDirective,
                recurso: evento.blockedURI,
                disposicao: evento.disposition,
            });
        });
    });

    const respostaLogin = await page.goto('/login', { waitUntil: 'load' });
    const nonceLogin = await validarRespostaCsp(page, respostaLogin);
    expect(await page.evaluate(() => window.__violacoesCsp)).toEqual([]);

    await page.getByLabel('E-mail').fill(email);
    await page.getByLabel('Palavra-passe').fill(password);

    const respostaPainelPromise = page.waitForResponse((resposta) =>
        new URL(resposta.url()).pathname === '/painel'
        && resposta.request().isNavigationRequest()
    );

    await page.getByRole('button', { name: 'Entrar' }).click();

    const respostaPainel = await respostaPainelPromise;
    expect(respostaPainel.status()).toBe(200);
    await expect(page).toHaveURL(/\/painel$/);
    await expect(page.getByRole('heading', { name: /Olá,/ })).toBeVisible();

    const noncePainel = await validarRespostaCsp(page, respostaPainel);
    expect(noncePainel).not.toBe(nonceLogin);
    expect(await page.evaluate(() => window.__violacoesCsp)).toEqual([]);
});

