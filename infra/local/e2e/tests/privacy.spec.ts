import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { acceptSignUpTerms, expectBranded, mailText, screenshot, verificationLink } from './support';

/**
 * LGPD: a customer who has not paid anything reads the policy, sees and downloads the own data,
 * gives and withdraws the consent to promotions, opens a request and deletes the account.
 */
const email = `titular-${Date.now()}@example.com`;
const password = 'Titular-E2e-2026!';

test('a customer sees, downloads and deletes the own data without paying', async ({ page, request }) => {
    await test.step('signs up accepting the policy and the terms', async () => {
        await page.goto('/register');
        await expect(page.getByRole('link', { name: 'política de privacidade' })).toHaveAttribute('href', /\/privacidade$/);
        await page.locator('#name').fill('Titular E2E');
        await page.locator('#email').fill(email);
        await page.locator('#password').fill(password);
        await page.locator('#password_confirmation').fill(password);
        await acceptSignUpTerms(page);
        await page.getByRole('button', { name: 'Register' }).click();
        await page.waitForURL(/\/verify/);
        await page.goto(await verificationLink(request, email));
        await page.waitForURL((url) => !url.pathname.startsWith('/email/verify'));
    });

    await test.step('reads the privacy policy signed in, before paying', async () => {
        await page.goto('/privacidade');
        await expect(page.getByRole('heading', { name: 'Política de Privacidade', exact: true })).toBeVisible();
        await expectBranded(page);
    });

    await test.step('opens Privacy and data and downloads a copy of the data', async () => {
        await page.goto('/platform/privacy');
        await expect(page.getByRole('heading', { name: 'Privacidade e dados', exact: true })).toBeVisible();
        await expect(page.getByText(email).first()).toBeVisible();
        await expectBranded(page);
        await screenshot(page, 'privacy-and-data');

        const download = page.waitForEvent('download');
        await page.getByRole('link', { name: 'Baixar uma cópia completa (JSON)' }).click();
        const file = await (await download).path();
        const data = JSON.parse(readFileSync(file, 'utf8')) as { account: { email: string }; privacy: { consents: Array<{ purpose: string }> } };
        expect(data.account.email).toBe(email);
        expect(data.privacy.consents.map((consent) => consent.purpose)).toEqual(expect.arrayContaining(['policy', 'adult', 'marketing']));
    });

    await test.step('gives and withdraws the consent to promotions', async () => {
        const promotions = page.getByLabel('Quero receber promoções e novidades da plataforma.');
        await promotions.check();
        await expect(page.getByText('Você vai receber promoções e novidades.')).toBeVisible();
        await promotions.uncheck();
        await expect(page.getByText('Você não vai mais receber promoções e novidades.')).toBeVisible();
    });

    await test.step('asks something about the data', async () => {
        await page.locator('select[name="requestType"]').selectOption('access');
        await page.locator('#requestMessage').fill('Quero saber quais dados vocês guardam.');
        await page.getByRole('button', { name: 'Enviar solicitação' }).click();
        await expect(page.getByText('Solicitação enviada.')).toBeVisible();
        await expect(page.getByText('Quero saber quais dados vocês guardam.')).toBeVisible();
    });

    await test.step('deletes the account, is told by e-mail and can no longer sign in', async () => {
        await page.locator('#deletePassword').fill(password);
        await page.locator('#deleteConfirmation').fill('EXCLUIR');
        // With a listener, Playwright leaves the confirm() to it, and the click only returns once
        // the dialog is answered: answer it in the listener.
        let asked = '';
        page.once('dialog', async (dialog) => {
            asked = dialog.message();
            await dialog.accept();
        });
        await page.getByRole('button', { name: 'Excluir minha conta' }).click();
        await page.waitForURL(/\/login/);
        expect(asked).toContain('Excluir a sua conta');

        const notice = await mailText(request, email, /exclu/i);
        expect(notice).toContain('Excluímos a sua conta');

        await page.locator('input[name="email"]').fill(email);
        await page.locator('input[name="password"]').fill(password);
        await page.locator('input[name="password"]').press('Enter');
        await expect(page).toHaveURL(/\/login/);
        await screenshot(page, 'after-deleting-the-account');
    });
});
