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
        elementos.map((elemento) => elemento.getAttribute('nonce'))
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
