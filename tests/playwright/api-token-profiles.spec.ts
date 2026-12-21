import { expect, test } from '@playwright/test';
import { expectNoBlockingViolations } from './support/axe';
import { hasHorizontalOverflow } from './support/shell';

// FLE-422: the token profile admin page and the member's "My API tokens" page render without horizontal overflow
// and without blocking accessibility violations. Behaviour (re-auth, scopes, audit, revoke) is in
// app/tests/Functional/Admin/ApiTokenProfileTest.php.

test.describe('API token profiles', () => {
  test('the profile admin page fits the screen @phone @smoke', async ({ page }) => {
    await page.goto('/admin/api-token-profiles');
    await expect(page.getByTestId('api-token-profile-add')).toBeVisible();
    expect(await hasHorizontalOverflow(page)).toBe(false);
    await expectNoBlockingViolations(page, 'api token profiles');
  });

  test('the member token page fits the screen @phone @smoke', async ({ page }) => {
    await page.goto('/account/tokens');
    await expect(page.getByTestId('account-token-mint')).toBeVisible();
    expect(await hasHorizontalOverflow(page)).toBe(false);
    await expectNoBlockingViolations(page, 'my api tokens');
  });
});
