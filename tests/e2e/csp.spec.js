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

async function observarViolacoesCsp(page) {
    expect(await page.evaluate(() => window.__violacoesCsp)).toEqual([]);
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
    await observarViolacoesCsp(page);

    const respostaPublica = await page.goto('/', { waitUntil: 'load' });
    const noncePublico = await validarRespostaCsp(page, respostaPublica);
    await observarViolacoesCsp(page);

    expect(noncePublico).not.toBe(nonceLogin);
});

test('módulos autenticados recebem nonce CSP após login e provisionamento real', async ({ page }) => {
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
    await observarViolacoesCsp(page);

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

    let nonceAnterior = await validarRespostaCsp(page, respostaPainel);
    expect(nonceAnterior).not.toBe(nonceLogin);
    await observarViolacoesCsp(page);

    // O seeder usa RegistoEmpresaService: estes serviços e respetivas
    // permissões são provisionados pelo mesmo fluxo usado no registo real.
    const rotasModulos = [
        // Páginas Core autenticadas: conta, gestão de utilizadores e serviços.
        '/conta/seguranca',
        '/utilizadores',
        '/servicos',
        '/faturacao',
        '/faturacao/clientes',
        '/armazem',
        '/atelier/pedidos',
        '/estudiomusica/projetos',
        '/planos',
    ];

    for (const rota of rotasModulos) {
        const resposta = await page.goto(rota, { waitUntil: 'load' });

        expect(resposta.status(), `Estado HTTP de ${rota}`).toBe(200);
        expect(new URL(resposta.url()).pathname, `Rota final de ${rota}`).toBe(rota);

        const nonce = await validarRespostaCsp(page, resposta);
        expect(nonce, `Nonce novo em ${rota}`).not.toBe(nonceAnterior);
        nonceAnterior = nonce;

        await observarViolacoesCsp(page);

        if (rota === '/faturacao/clientes') {
            await page.getByText('+ Novo cliente', { exact: true }).click();
            await expect(page.getByRole('button', { name: 'Guardar cliente' })).toBeVisible();
            await observarViolacoesCsp(page);
        }
    }
});

test('browser envia uma violação CSP real ao endpoint de relatórios', async ({ page }) => {
    await page.goto('/login', { waitUntil: 'load' });

    const violacaoPromise = page.evaluate(() => new Promise((resolve) => {
        document.addEventListener('securitypolicyviolation', (evento) => {
            resolve({
                diretiva: evento.violatedDirective,
                disposicao: evento.disposition,
            });
        }, { once: true });
    }));

    const respostaRelatorioPromise = page.waitForResponse((resposta) => {
        const url = new URL(resposta.url());

        return url.pathname === '/api/csp-report'
            && resposta.request().method() === 'POST';
    });

    // Um bloco de estilo sem nonce viola style-src mesmo quando inserido no DOM.
    // Em Report-Only o estilo pode aplicar-se, mas o browser deve reportar a violação.
    await page.evaluate(() => {
        const estilo = document.createElement('style');
        estilo.textContent = 'body { --csp-e2e-report: 1; }';
        document.head.append(estilo);
    });

    const violacao = await violacaoPromise;
    expect(violacao.diretiva).toContain('style-src');
    expect(violacao.disposicao).toBe('report');

    const respostaRelatorio = await respostaRelatorioPromise;

    expect(respostaRelatorio.status()).toBe(204);
    expect(respostaRelatorio.request().headers()['content-type']).toContain('application/csp-report');
});
