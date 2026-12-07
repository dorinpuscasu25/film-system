import { test as setup } from '@playwright/test';
import { loginThroughUi, storageState } from '../support/auth';
import { adminCredentials, seed } from '../support/seed';

/** Signs in once per role through the real login screen (password + emailed code) and keeps the session. */
setup('titular A signs in to the admin panel', async ({ page }) => {
  const { producer, password } = seed();
  await loginThroughUi(page, producer.email, password);
  await page.context().storageState({ path: storageState.producer });
});

setup('admin signs in to the admin panel', async ({ page }) => {
  const admin = adminCredentials();
  setup.skip(admin === null, 'No admin login: set E2E_ADMIN_EMAIL / E2E_ADMIN_PASSWORD');
  await loginThroughUi(page, admin!.email, admin!.password);
  await page.context().storageState({ path: storageState.admin });
});
