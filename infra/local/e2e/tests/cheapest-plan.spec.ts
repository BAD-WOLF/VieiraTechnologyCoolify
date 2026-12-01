import { expect, test } from '@playwright/test';
import { acceptSignUpTerms, expectBranded, screenshot, verificationLink } from './support';

/**
 * A customer on the cheapest plan brings a Docker Compose project as it is in its repository
 * (a database volume, the folder of the project mounted and host ports), changes the compose
 * file location and deploys it. What would break is fixed in the deployment and said so (the log
 * is in Portuguese or English); what the user sets afterwards wins. Needs a node (the local
 * environment of infra/local, E2E_NODE=1).
 */
const withNode = Boolean(process.env.E2E_NODE);
const repository = 'https://github.com/clemdesign/docker-symfony-demo';
const fixed = '(?:Fixed automatically|Corrigido automaticamente)';

test('a customer on the cheapest plan deploys a Docker Compose project as it is in the repository', async ({ browser, request }, testInfo) => {
    test.skip(!withNode, 'Needs a node: run it in the local environment (infra/local) with E2E_NODE=1.');

    const email = `basico-${Date.now()}@example.com`;
    const password = 'Basico-E2e-2026!';
    const context = await browser.newContext({ baseURL: testInfo.project.use.baseURL, locale: 'pt-BR' });
    const page = await context.newPage();
    const planErrors = page.getByText(/Não incluído no seu plano|Not included in your plan/);
    // Errors shown as toasts disappear after a few seconds: keep them for the failure message.
    const toasts: string[] = [];
    page.on('response', async (response) => {
        if (!response.url().includes('/livewire/update')) {
            return;
        }
        try {
            const body = (await response.json()) as { components?: Array<{ effects?: { dispatches?: Array<{ name: string; params?: unknown }> } }> };
            for (const component of body.components ?? []) {
                for (const dispatch of component.effects?.dispatches ?? []) {
                    if (['error', 'warning'].includes(dispatch.name)) {
                        toasts.push(`${dispatch.name}: ${JSON.stringify(dispatch.params)}`);
                    }
                }
            }
        } catch {
            // Not JSON (a redirect or an error page).
        }
    });
    const withToasts = async (step: () => Promise<void>) => {
        try {
            await step();
        } catch (error) {
            throw new Error(`${(error as Error).message}\n\nToasts shown so far:\n${toasts.join('\n') || '(none)'}`);
        }
    };
    // A wait that fails says what the page showed (the log of the deployment, a toast).
    const explained = async (what: string, wait: () => Promise<unknown>) => {
        try {
            await wait();
        } catch (error) {
            const end = (await page.locator('body').innerText().catch(() => '')).slice(-4000);
            throw new Error(`${what}: ${(error as Error).message}\n\nEnd of the page:\n${end}`);
        }
    };
    // Within the 15 minutes of the test, so a line that never comes is reported.
    const logged = (text: RegExp) => explained(`the deployment log line ${text}`, () => expect(page.getByText(text).first()).toBeVisible({ timeout: 6 * 60_000 }));
    // The page stops refreshing the log once it sees the deployment over, and the deployment
    // writes its last lines after that: once it is over, the page is loaded again with all of them.
    const finished = async () => {
        await explained('the end of the deployment', () => expect(page.getByText(/Deployment is\s+(Finished|Failed)/).first()).toBeVisible({ timeout: 6 * 60_000 }));
        await page.reload();
    };

    try {
        await test.step('signs up and pays the cheapest plan', async () => {
            await page.goto('/register');
            await page.locator('#name').fill('Cliente Básico');
            await page.locator('#email').fill(email);
            await page.locator('#password').fill(password);
            await page.locator('#password_confirmation').fill(password);
            await acceptSignUpTerms(page);
            await page.getByRole('button', { name: 'Register' }).click();
            await page.waitForURL(/\/verify/);
            await page.goto(await verificationLink(request, email));
            await page.waitForURL((url) => !url.pathname.startsWith('/email/verify'));

            await page.goto('/subscription');
            await page.locator('[wire\\:key="plan-basic"]').getByRole('button', { name: 'Assinar' }).click();
            await page.locator('#profile\\.name').fill('Cliente Básico');
            await page.locator('#profile\\.document').fill('529.982.247-25');
            await page.getByRole('button', { name: 'Salvar e continuar' }).click();
            await page.getByRole('button', { name: 'Simular pagamento (testes)' }).click();
            await expect(page.getByText('Pagamento confirmado')).toBeVisible();
        });

        await test.step('adds the repository with the Docker Compose build pack', async () => {
            await page.goto('/platform/onboarding');
            await page.locator('#projectName').fill('Symfony');
            await page.getByRole('button', { name: 'Criar e publicar minha primeira aplicação' }).click();
            await page.waitForURL(/\/new/, { timeout: 120_000 });
            await page.getByText('Public Repository', { exact: true }).click();
            await page.locator('#repository_url').fill(repository);
            await page.getByRole('button', { name: 'Check repository' }).click();
            await page.locator('select[wire\\:model\\.live="build_pack"]').selectOption('dockercompose');
            await expect(page.getByText('Docker Compose Location')).toBeVisible();
            await page.getByRole('button', { name: 'Continue' }).click();
            await page.waitForURL(/\/application\//, { timeout: 60_000 });
        });

        await test.step('changes the compose file from .yaml to .yml and the services load', () => withToasts(async () => {
            // The repository has docker-compose.yml; the default location is /docker-compose.yaml,
            // which the page tries to read first (and reports as not found).
            const location = page.locator('#application\\.docker_compose_location');
            await expect(location).toBeEnabled({ timeout: 3 * 60_000 });
            await location.fill('/docker-compose.yml');
            await page.locator('form').filter({ has: location }).getByRole('button', { name: 'Save' }).click();
            await expect(page.getByText('Domains for phpmyadmin')).toBeVisible({ timeout: 3 * 60_000 });
            await expect(page.getByText('Domains for nginx')).toBeVisible();
            await expect(location).toHaveValue('/docker-compose.yml');
            await expect(planErrors).toHaveCount(0);
            // What the report did: a domain for every service, php-fpm (FastCGI) included.
            for (const service of ['php-fpm', 'nginx', 'phpmyadmin']) {
                await page.locator('div.flex.items-end').filter({ hasText: `Domains for ${service}` }).getByRole('button', { name: 'Generate Domain' }).click();
                await expect(page.locator(`[id="parsedServiceDomains.${service.replace('-', '_')}.domain"]`)).not.toHaveValue('', { timeout: 30_000 });
            }
            await page.locator('form').filter({ has: location }).getByRole('button', { name: 'Save' }).click();
            await expect(planErrors).toHaveCount(0);
            await expectBranded(page);
            await screenshot(page, 'cheapest-plan-compose-loaded');
        }));

        let configuration = '';
        await test.step('deploys: the project folder is kept by itself and the host ports become internal', () => withToasts(async () => {
            configuration = page.url();
            // Nobody turns on "Preserve Repository During Deployment": the mounts of the project do.
            await page.getByRole('button', { name: 'Deploy' }).first().click();
            await expect(page.getByText(/Preserving the repository on the server \(turned on for this application\): php-fpm mounts \. at \/app\//).first()).toBeVisible({ timeout: 5 * 60_000 });
            await expect(page.getByText(/Service "php-fpm": host ports .* are not published on the platform/).first()).toBeVisible({ timeout: 5 * 60_000 });
            await expect(page.getByText('Pulling & building required images.').first()).toBeVisible({ timeout: 5 * 60_000 });
            await expect(page.getByText(/mounts a directory of the project/)).toHaveCount(0);
            await expect(planErrors).toHaveCount(0);
            await screenshot(page, 'cheapest-plan-compose-deploying');
        }));

        await test.step('after the start: php-fpm loses its domain, nginx gets the Host it serves, Composer is explained', async () => {
            await logged(/New container started\./);
            // Found by what the port answers (twice), not by the name of the service.
            await logged(/Service php-fpm speaks FastCGI on port 9001, not HTTP: a domain there can only answer 502\. Its domain .* was removed/);
            await logged(new RegExp(`${fixed}: removed the domains of services that do not speak HTTP: php-fpm: http://`));
            // The default server of the image says 404 for the domain; server_name localhost is the application.
            await logged(new RegExp(`${fixed}: service nginx answers 404 for .* but \\d{3} for localhost on port 80: its HTTP server does not serve the domain\\. The proxy now sends it Host: localhost`));
            await logged(/Started php-fpm again without a route of the proxy\./);
            await logged(/Started nginx again with the Host its HTTP server serves\./);
            await logged(/Service php-fpm: \/app\/vendor\/autoload\.php does not exist in the container/);
            await logged(/Composer 2 cannot install: ocramius\/package-versions 1\.4\.2 \(composer-plugin-api \^1\.0\.0\), symfony\/flex v1\.5\.3/);
            await finished();
            await logged(/Gracefully shutting down build container/);
            await expect(page.getByText(/The image was built and the containers were created, but/)).toHaveCount(0);
            // phpMyAdmin (Apache) speaks HTTP however slowly it answers, read by the commands of
            // BusyBox in the helper image.
            await expect(page.getByText(/Service phpmyadmin does not speak HTTP/)).toHaveCount(0);
            await expect(page.getByText(/phpmyadmin: http:\/\//)).toHaveCount(0);
            await screenshot(page, 'cheapest-plan-compose-verified');
        });

        await test.step('the configuration tells why php-fpm has no domain, the Host it set, and keeps the project folder', async () => {
            await page.goto(configuration);
            const preserve = page.locator('input[type="checkbox"][wire\\:model="application.settings.is_preserve_repository_enabled"]');
            await expect(preserve).toBeChecked({ timeout: 60_000 });
            await expect(page.getByText(/that port 9001 speaks fastcgi, not HTTP/)).toBeVisible({ timeout: 60_000 });
            await expect(page.getByRole('button', { name: 'Route it again' })).toBeVisible();
            await expect(page.getByText('Domains for nginx')).toBeVisible();
            await expect(page.getByText('Domains for phpmyadmin')).toBeVisible();
            await expect(page.getByText('Domains for php-fpm')).toHaveCount(0);
            await expect(page.locator('[id="parsedServiceDomains.nginx.upstream_host"]')).toHaveValue('localhost');
            await expect(page.getByText(/Set automatically by a deployment: the HTTP server of nginx served/)).toBeVisible();
        });

        await test.step('nginx serves its domain with the Host the deployment set, until the user clears it', () => withToasts(async () => {
            const statusOf = async (url: string) => {
                const tab = await page.context().newPage();
                const response = await tab.goto(url);
                const code = response?.status();
                await tab.close();
                return code;
            };
            const nginx = (await page.locator('[id="parsedServiceDomains.nginx.domain"]').inputValue()).split(',')[0];
            const phpmyadmin = (await page.locator('[id="parsedServiceDomains.phpmyadmin.domain"]').inputValue()).split(',')[0];
            // Through the real proxy: the server of the application answers (without its
            // dependencies, with an error, not 404), and phpMyAdmin its login page.
            await expect.poll(() => statusOf(nginx), { timeout: 120_000 }).not.toBe(404);
            await expect.poll(() => statusOf(phpmyadmin), { timeout: 120_000 }).toBe(200);

            // The user takes it back: the next deployment keeps it cleared, and only says why.
            const upstreamHost = page.locator('[id="parsedServiceDomains.nginx.upstream_host"]');
            await upstreamHost.fill('');
            await page.locator('form').filter({ has: page.locator('#application\\.docker_compose_location') }).getByRole('button', { name: 'Save' }).click();
            await explained('saving the Host', () => expect(page.getByText('Application settings updated!').first()).toBeVisible({ timeout: 60_000 }));
            await page.reload();
            await expect(upstreamHost).toHaveValue('', { timeout: 60_000 });
            await page.getByRole('button', { name: /^(Redeploy|Deploy)$/ }).first().click();
            await explained('opening the deployment', () => page.waitForURL(/\/deployment\/[^/]+$/, { timeout: 60_000 }));
            await logged(/Service nginx answers 404 for .* but \d{3} for localhost on port 80: its HTTP server does not serve the domain .* set "Host sent to nginx" to localhost/);
            await finished();
            await logged(/Gracefully shutting down build container/);
            await expect(page.getByText(new RegExp(`${fixed}: service nginx`))).toHaveCount(0);
            await expect(page.getByText(/The proxy sends Host: localhost to service nginx/)).toHaveCount(0);
            await expect.poll(() => statusOf(nginx), { timeout: 120_000 }).toBe(404);
        }));
    } finally {
        await context.close();
    }
});
