# 0003: Look for a lost charge before creating another one

Date: 2026-12-27. Status: accepted.

## Context

The bank can create a charge and the answer can still be lost, for example after a timeout. The store did not save anything about this attempt. When the customer tried again, the plugin created a second charge.

The customer never saw the first QR code, so a double payment is unlikely. But the store owner sees two charges for one order, and nobody knows why.

## Options

| Option | Good | Bad |
| --- | --- | --- |
| Look for the charge and reuse it | One charge for each order. The sale does not stop. | Depends on the list of charges in the API. |
| Block a new try until the store owner checks the bank | Never creates a second charge. | Can lose the sale. |
| Always create a new charge | Simple. | Two charges for one order, with no warning. |
| Idempotency header | The bank avoids the second charge. | We could not confirm the header name in the BTG documentation. |

## Decision

Look for the charge and reuse it.

- Before it calls the bank, the plugin saves a mark on the order. The mark stays if the process dies or if the answer is lost.
- On the next try, the plugin lists the charges and looks for the order number in the tags.
- It reuses a charge only if the amount is the same, the charge is not expired or unlinked, and the Pix code is available.
- If it finds nothing, or if the search fails, it creates a new charge and adds a note to the order. The note asks the store owner to check the bank.
- If the bank refuses the request (HTTP 4xx, except 408 and 409), the charge does not exist and the mark is removed.

The plugin still does not create a charge again by itself. A new try always starts with the customer.

## What we lose

- The customer waits up to 10 more seconds on a new try, while the plugin looks for the charge.
- The format of the list is not confirmed with the real API. If the list does not have the tags or the amount, the plugin creates a new charge and adds the note.
- The plugin reads only the first page of the list. A store with many charges can miss the lost one.
