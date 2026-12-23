import { test, expect } from '@playwright/test';
import { login, testUsers } from './helpers/auth.js';

/**
 * The project details panel: saving, closing, discarding, attachments and the
 * overwrite warning. These are all Alpine behaviour PHPUnit can't see.
 */
const panel = page => page.locator('#project-details-panel');
const editor = page => page.locator('#project-details-description');
const saved = page => panel(page).locator('[role="status"]');
const attachments = page => panel(page).locator('[data-project-attachments] li');

async function createProject(page, name) {
  await page.goto('/projects/create');
  await page.fill('#name', name);
  await page.click('button[type="submit"]');
  await page.waitForURL(/\/projects\/\d+$/);
}

async function openDetails(page) {
  await page.getByTitle('More options').click();
  await page.getByRole('button', { name: 'Details', exact: true }).click();
  await expect(panel(page)).toBeVisible();
}

async function writeDescription(page, text) {
  await page.click('#project-description-edit');
  await editor(page).fill(text);
}

/** Answer the next confirm() and return what it asked. */
function answerDialog(page, accept) {
  return new Promise(resolve => page.once('dialog', async dialog => {
    const message = dialog.message();
    await (accept ? dialog.accept() : dialog.dismiss());
    resolve(message);
  }));
}

test.describe('Project Details Panel', () => {
  let errors;

  test.beforeEach(async ({ page }) => {
    // Alpine failures only show up here.
    errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await login(page, testUsers.user1.email);
  });

  test.afterEach(() => {
    expect(errors).toEqual([]);
  });

  test('save keeps the panel open and shows the rendered description', async ({ page }) => {
    await createProject(page, 'Panel Save');
    await openDetails(page);

    await writeDescription(page, 'A **bold** plan');
    await page.click('#project-details-save');

    await expect(saved(page)).toBeVisible();
    await expect(panel(page)).toBeVisible();
    await expect(editor(page)).toBeHidden();
    await expect(panel(page).locator('.markdown-body strong')).toHaveText('bold');
    await expect(page.locator('#project-description-edit')).toHaveText('Edit');

    // Nothing is unsaved, so Escape closes without asking.
    await page.keyboard.press('Escape');
    await expect(panel(page)).toBeHidden();
  });

  test('closing with unsaved changes asks first', async ({ page }) => {
    await createProject(page, 'Panel Discard');
    await openDetails(page);
    await writeDescription(page, 'Half typed');

    let asked = answerDialog(page, false);
    await page.keyboard.press('Escape');
    expect(await asked).toContain('Are you sure?');
    await expect(editor(page)).toHaveValue('Half typed');

    asked = answerDialog(page, true);
    await panel(page).getByRole('button', { name: 'Close', exact: true }).last().click();
    await asked;
    await expect(panel(page)).toBeHidden();

    await openDetails(page);
    await expect(panel(page).locator('.markdown-body')).toHaveText('No description');
  });

  test('a status change keeps the panel open and locks the description', async ({ page }) => {
    await createProject(page, 'Panel Status');
    await openDetails(page);

    await page.selectOption('#project-details-status', 'done');
    await Promise.all([page.waitForEvent('load'), page.click('#project-details-save')]);

    await expect(panel(page)).toBeVisible();
    await expect(page.locator('#project-details-status')).toHaveValue('done');
    await expect(page.locator('#project-description-edit')).toHaveCount(0);
  });

  test('changing assignees updates the panel without closing it', async ({ page }) => {
    await createProject(page, 'Panel People');
    await openDetails(page);

    await panel(page).getByLabel(testUsers.user2.name).check();
    await page.click('#project-details-save');

    await expect(saved(page)).toBeVisible();
    await expect(panel(page).getByLabel(testUsers.user2.name)).toBeChecked();
  });

  test('attachments upload and delete without losing typed text', async ({ page }) => {
    await createProject(page, 'Panel Files');
    await openDetails(page);
    await writeDescription(page, 'Still typing');

    await page.setInputFiles('#project-details-attachments', {
      name: 'measurements.txt', mimeType: 'text/plain', buffer: Buffer.from('12ft x 9ft'),
    });
    await expect(attachments(page)).toHaveCount(1);
    await expect(attachments(page).locator('a')).toHaveText('measurements.txt');
    await expect(editor(page)).toHaveValue('Still typing');

    const href = await attachments(page).locator('a').getAttribute('href');
    expect(await (await page.request.get(href)).text()).toBe('12ft x 9ft');

    const asked = answerDialog(page, true);
    await attachments(page).getByRole('button', { name: 'Delete' }).click();
    expect(await asked).toContain('measurements.txt');
    await expect(attachments(page)).toHaveCount(0);
  });

  test('several files can be uploaded in one go', async ({ page }) => {
    await createProject(page, 'Panel Many Files');
    await openDetails(page);

    await page.setInputFiles('#project-details-attachments', ['one.txt', 'two.txt', 'three.txt'].map(name => (
      { name, mimeType: 'text/plain', buffer: Buffer.from(name) }
    )));

    await expect(attachments(page).locator('a')).toHaveText(['one.txt', 'two.txt', 'three.txt']);
  });

  test('saving over someone else\'s description warns instead of overwriting', async ({ page, browser }) => {
    await createProject(page, 'Panel Conflict');
    await openDetails(page);
    await panel(page).getByLabel(testUsers.user2.name).check();
    await page.click('#project-details-save');
    await expect(saved(page)).toBeVisible();

    const other = await (await browser.newContext()).newPage();
    await login(other, testUsers.user2.email);
    await other.goto(page.url());
    await openDetails(other);

    await writeDescription(page, 'Owner version');
    await writeDescription(other, 'Member version');
    await other.click('#project-details-save');
    await expect(saved(other)).toBeVisible();

    await page.click('#project-details-save');
    await expect(panel(page).locator('pre')).toHaveText('Member version');
    await expect(editor(page)).toHaveValue('Owner version');

    // Saving again is the deliberate overwrite.
    await page.click('#project-details-save');
    await expect(saved(page)).toBeVisible();
    await expect(panel(page).locator('.markdown-body')).toHaveText('Owner version');

    await other.context().close();
  });
});
