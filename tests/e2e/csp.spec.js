import { expect, test } from '@playwright/test';
import { createHmac } from 'node:crypto';


const paginasPublicas = [
    { caminho: '/', titulo: 'Um só sistema para gerir o teu negócio' },
    { caminho: '/login', titulo: 'Iniciar sessão' },
    { caminho: '/registo', titulo: 'Regista a tua empresa' },
    { caminho: '/esqueci-palavra-passe', titulo: 'Recuperar palavra-passe' },
];


const segredoTOTP = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

function gerarTOTP(segredo, instante = Math.floor(Date.now() / 1000)) {
    const alfabeto = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    const normalizado = segredo.replace(/=+$/, '');
    let bits = '';

    for (const caractere of normalizado) {
        const valor = alfabeto.indexOf(caractere);

        if (valor < 0) {
            throw new Error('Segredo Base32 inválido.');
        }

        bits += valor.toString(2).padStart(5, '0');
    }

    const bytes = [];

    for (let i = 0; i + 8 <= bits.length; i += 8) {
        bytes.push(parseInt(bits.slice(i, i + 8), 2));
    }

    const chave = Buffer.from(bytes);
    const passo = Math.floor(instante / 30);
    const contador = Buffer.alloc(8);
    contador.writeBigUInt64BE(BigInt(passo));

    const hash = createHmac('sha1', chave).update(contador).digest();
    const deslocamento = hash[hash.length - 1] & 0x0f;

    const valor = (
        ((hash[deslocamento] & 0x7f) << 24) |
        (hash[deslocamento + 1] << 16) |
        (hash[deslocamento + 2] << 8) |
        hash[deslocamento + 3]
    ) >>> 0;

    return String(valor % 1_000_000).padStart(6, '0');
}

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


test('a conta autenticada consegue listar e revogar apenas a sessão remota', async ({ page }) => {
    await page.goto('/login');
    await page.locator('#email').fill('e2e-seguranca@teste.ao');
    await page.locator('#password').fill('Senha-E2E-2026!');
    await page.getByRole('button', { name: 'Entrar' }).click();

    await expect(page).toHaveURL(/\/painel$/);
    await page.goto('/conta/seguranca');

    const dispositivos = page.getByRole('heading', { name: 'Dispositivos com sessão iniciada' }).locator('..');
    await expect(dispositivos).toContainText('Este dispositivo');
    await expect(dispositivos).toContainText('Outro dispositivo');

    const sessaoRemota = page.locator('form[action$="/conta/seguranca/sessoes/revogar"]');
    await expect(sessaoRemota).toHaveCount(1);
    await sessaoRemota.locator('input[name="password"]').fill('Senha-E2E-2026!');
    await sessaoRemota.getByRole('button', { name: 'Terminar sessão' }).click();

    await expect(page.getByText('A sessão selecionada foi terminada.')).toBeVisible();
    await expect(dispositivos.getByText('Outro dispositivo')).toHaveCount(0);
    await expect(dispositivos.locator('form[action$="/conta/seguranca/sessoes/revogar"]')).toHaveCount(0);
    await expect(dispositivos.getByText('Este dispositivo')).toBeVisible();
});
test('a palavra-passe não autentica a conta sem concluir o desafio de 2FA', async ({ page }) => {
    await page.goto('/login');
    await page.locator('#email').fill('e2e-2fa@teste.ao');
    await page.locator('#password').fill('Senha-E2E-2026!');
    await page.getByRole('button', { name: 'Entrar' }).click();

    await expect(page).toHaveURL(/\/dois-fatores\/desafio$/);
    await expect(page.getByRole('heading', { name: 'Verificação em dois passos' })).toBeVisible();
    await expect(page.locator('#codigo')).toBeVisible();
});

test('um código de segundo fator inválido não autentica a conta', async ({ page }) => {
    await page.goto('/login');
    await page.locator('#email').fill('e2e-2fa@teste.ao');
    await page.locator('#password').fill('Senha-E2E-2026!');
    await page.getByRole('button', { name: 'Entrar' }).click();

    await expect(page).toHaveURL(/\/dois-fatores\/desafio$/);
    await page.locator('#codigo').fill('000000');
    await page.getByRole('button', { name: 'Verificar' }).click();

    await expect(page).toHaveURL(/\/dois-fatores\/desafio$/);
    await expect(page.getByText('O código indicado não é válido.')).toBeVisible();
    await expect(page.locator('#codigo')).toBeVisible();
});

test('um código de recuperação autentica uma vez e não pode ser reutilizado', async ({ page }) => {
    await page.goto('/login');
    await page.locator('#email').fill('e2e-2fa@teste.ao');
    await page.locator('#password').fill('Senha-E2E-2026!');
    await page.getByRole('button', { name: 'Entrar' }).click();

    await expect(page).toHaveURL(/\/dois-fatores\/desafio$/);

    await page.locator('#codigo').fill('E2ERECUPXY');
    await page.getByRole('button', { name: 'Verificar' }).click();

    await expect(page).toHaveURL(/\/painel$/);
    await expect(page.getByText(/Entraste com um código de recuperação\. Restam 0\./)).toBeVisible();

    // Elimina o cookie para iniciar uma nova autenticação independente.
    await page.context().clearCookies();

    await page.goto('/login');
    await page.locator('#email').fill('e2e-2fa@teste.ao');
    await page.locator('#password').fill('Senha-E2E-2026!');
    await page.getByRole('button', { name: 'Entrar' }).click();

    await expect(page).toHaveURL(/\/dois-fatores\/desafio$/);

    await page.locator('#codigo').fill('E2ERECUPXY');
    await page.getByRole('button', { name: 'Verificar' }).click();

    await expect(page).toHaveURL(/\/dois-fatores\/desafio$/);
    await expect(page.getByText('O código indicado não é válido.')).toBeVisible();
});


test('um TOTP válido autentica e o mesmo código não pode ser reutilizado', async ({ page }) => {
    const codigo = gerarTOTP(segredoTOTP);

    await page.goto('/login');
    await page.locator('#email').fill('e2e-2fa@teste.ao');
    await page.locator('#password').fill('Senha-E2E-2026!');
    await page.getByRole('button', { name: 'Entrar' }).click();

    await expect(page).toHaveURL(/\/dois-fatores\/desafio$/);
    await page.locator('#codigo').fill(codigo);
    await page.getByRole('button', { name: 'Verificar' }).click();

    await expect(page).toHaveURL(/\/painel$/);

    // Iniciar uma nova autenticação sem reutilizar a sessão anterior.
    await page.context().clearCookies();

    await page.goto('/login');
    await page.locator('#email').fill('e2e-2fa@teste.ao');
    await page.locator('#password').fill('Senha-E2E-2026!');
    await page.getByRole('button', { name: 'Entrar' }).click();

    await expect(page).toHaveURL(/\/dois-fatores\/desafio$/);
    await page.locator('#codigo').fill(codigo);
    await page.getByRole('button', { name: 'Verificar' }).click();

    await expect(page).toHaveURL(/\/dois-fatores\/desafio$/);
    await expect(page.getByText('O código indicado não é válido.')).toBeVisible();
});
