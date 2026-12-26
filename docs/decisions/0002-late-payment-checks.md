# 0002: Check a charge for seven days after its due date

Date: 2026-12-26. Status: accepted.

## Context

The BTG webhook tells the store about a payment. If the webhook is lost, scheduled checks ask the API for the charge status.

Version 0.2.3 stopped the checks one hour after the charge expired. If the API was down during that time, a customer could pay before the due date and the order was never confirmed. A test with a real store showed this problem.

## Options

| Option | Good | Bad |
| --- | --- | --- |
| Check for seven days, less often | Covers a long outage. The store owner does nothing. | More API calls for orders that nobody will pay. |
| Check for one day, then add a note to the order | Fewer API calls. | Someone has to read the note and check the bank. |
| Use only the webhook | No extra calls. | A lost webhook means a lost confirmation. |

## Decision

Check for seven days after the due date.

- First day: one check per hour. After that: one check every six hours.
- A check that runs late, for example because the site was offline, still asks the bank one last time.
- After that, the order is marked and the plugin does not select it again.
- The sweep that looks for lost checks now ignores orders that already have a check on time. Before, old unpaid orders could use all of its 50 places.

## What we lose

- About 48 more API calls for each order that is never paid. We do not know the BTG rate limits.
- An outage longer than seven days still needs a manual check with **Verificar pagamento agora**.
- A cancelled order can become paid some days later, if the customer really paid. The store owner has to deliver or refund it.
