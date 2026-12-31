'use strict';

const { address } = require('./server.js');

/** For Vitest and Jest: starts one server before all tests, which the process of each test file then finds in STRIPE_FAKE_URL. */
module.exports = async () => {
  process.env.STRIPE_FAKE_URL = await address();
};
