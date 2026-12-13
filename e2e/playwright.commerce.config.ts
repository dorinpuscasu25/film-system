import { defineConfig } from '@playwright/test';
import cms from './playwright.cms.config';

export default defineConfig({
  ...cms,
  testMatch: 'rental-commerce.spec.ts',
  webServer: Array.isArray(cms.webServer) ? cms.webServer.slice(1) : cms.webServer,
});
