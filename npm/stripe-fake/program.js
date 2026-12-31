'use strict';

const isWindows = process.platform === 'win32';

/** Finds the program for this computer, which npm installed as an optional dependency. */
exports.find = () => {
  const target = `${process.platform}-${process.arch}`;
  // npm refused the first of these names without a scope, so newer packages have one.
  const name = `${['win32-x64', 'darwin-x64'].includes(target) ? '@jonobuilds/' : ''}stripe-fake-${target}`;
  try {
    return require.resolve(`${name}/stripe-fake${isWindows ? '.exe' : ''}`);
  } catch {
    throw new Error(
      `stripe-fake has no program for ${process.platform} on ${process.arch}, or npm left out ${name}.\n` +
        'It runs on Linux, on Macs, and on Windows with an x64 processor. Install it again without --omit=optional, or use the Composer package.',
    );
  }
};
