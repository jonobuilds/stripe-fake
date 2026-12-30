---
description: The versions of stripe-php, Stripe's API and Pest that the fake works with, and how they are tested.
---

# Supported versions

Every stable release of stripe-php from 12.8.1 to 24.0.0 works, which is 99 releases and 32 API versions. The fake answers in the API version of the release that you have installed.

## Pest

Pest 3, 4 and 5 work. Each is tested on every change with one PHP version:

| Pest | Tested with | PHP that Pest needs |
| --- | --- | --- |
| 3 | PHP 8.3 | 8.2 or later |
| 4 | PHP 8.4 | 8.3 or later |
| 5 | PHP 8.5 | 8.4 or later |

The fake itself needs PHP 8.3 or later, also with Pest 3.

## Tested on every change

GitHub Actions runs the full suite on these, with the network blocked:

| stripe-php | Stripe API version | PHP and Pest |
| --- | --- | --- |
| 12.8.1 | 2023-08-16 | PHP 8.3 with Pest 3, PHP 8.4 with Pest 4, PHP 8.5 with Pest 5 |
| 13.18.1 | 2023-10-16 | PHP 8.4 with Pest 4 |
| 14.10.1 | 2024-04-10 | PHP 8.4 with Pest 4 |
| 15.10.1 | 2024-06-20 | PHP 8.4 with Pest 4 |
| 16.6.1 | 2025-02-24.acacia | PHP 8.4 with Pest 4 |
| 17.6.1 | 2025-08-27.basil | PHP 8.4 with Pest 4 |
| 18.2.1 | 2025-10-29.clover | PHP 8.4 with Pest 4 |
| 19.4.2 | 2026-02-25.clover | PHP 8.4 with Pest 4 |
| 20.3.2 | 2026-06-24.dahlia | PHP 8.4 with Pest 4 |
| 21.3.3 | 2026-08-26.dahlia | PHP 8.4 with Pest 4 |
| 22.1.0 | 2026-10-28.endive | PHP 8.4 with Pest 4 |
| 23.1.0 | 2026-11-18.endive | PHP 8.4 with Pest 4 |
| 24.0.0 | 2026-12-16.endive | PHP 8.3 with Pest 3, PHP 8.4 with Pest 4, PHP 8.5 with Pest 5 |

## Tested once

The other 86 releases passed the full suite once, on 2026-12-29 with PHP 8.3, and are not tested again after every change. In a copy of the repository, `php tools/test-release.php 17.4.0` tests one of them.

## Compared with Stripe

What differs between API versions comes from Stripe's specification and changelog of each version. The answers of the versions in the table were also compared with Stripe test mode. Those of the 19 API versions in between were not.
