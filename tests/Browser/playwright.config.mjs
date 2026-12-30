import {defineConfig} from '@playwright/test';

export default defineConfig({
    testDir: '.',
    fullyParallel: true,
    timeout: 20_000,
    expect: {timeout: 5_000},
    reporter: process.env.CI ? 'github' : 'list',
    use: {viewport: {width: 900, height: 1000}, launchOptions: process.env.CHROMIUM ? {executablePath: process.env.CHROMIUM} : {}},
});
