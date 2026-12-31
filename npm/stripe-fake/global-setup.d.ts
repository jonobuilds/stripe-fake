/** For Vitest and Jest: starts one server before all tests, which the process of each test file then finds in `STRIPE_FAKE_URL`. */
declare function globalSetup(): Promise<void>;
export = globalSetup;
