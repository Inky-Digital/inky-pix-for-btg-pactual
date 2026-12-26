# 0001: Use GET_LOCK for payment locks

Date: 2026-12-26. Status: accepted.

## Context

Two processes can work on the same order at the same time. For example, a customer opens the payment page twice, or a webhook arrives during a scheduled check.

Version 0.2.3 used a row in `wp_options` as a lock, created with `add_option()`. Tests with real processes showed four problems:

- `add_option()` runs `INSERT ... ON DUPLICATE KEY UPDATE`. If two processes try in different seconds, both can believe that they have the lock. The result was two charges for one order, or one payment confirmed twice.
- If a process died, its lock stayed for two minutes and blocked the next checkout.
- After two minutes, the lock was removed even if its owner was still working.
- After the lock, `wc_get_order()` could return old data from memory. The second process did not see the new charge and created another one.

## Options

| Option | Good | Bad |
| --- | --- | --- |
| `GET_LOCK` | One owner at a time. The database releases it when the process dies. No table and no expiry time. | Depends on one database server and one connection. |
| Table with a unique key, an owner and an expiry time | Works with any database setup. Easy to inspect. | Needs a table, a cleanup job and a safe expiry time. A slow process can still lose its lock. |
| `SELECT ... FOR UPDATE` | Standard SQL. | The transaction stays open during the call to the bank, and other plugins can commit it. |

## Decision

Use `GET_LOCK`, in one class: `Inky_BTG_Lock`.

- Creating a charge does not wait. The second checkout gets the message "this charge is being created".
- Confirming a payment waits up to 10 seconds. If the first process dies, the second one confirms the order.
- After it gets the lock, the plugin clears the order caches and reads the order again.
- The lock name includes a hash of the database name and the table prefix, because `GET_LOCK` names are shared by the whole server.
- If the database refuses the lock, the plugin does not create the charge or confirm the order. It writes an error to the log.

## What we lose

- The lock is not safe with more than one primary database, such as a Galera cluster. Each server has its own locks.
- Plugins that send `SELECT` to a read replica can send the lock to the wrong server.
- If the database connection drops during the call to the bank, the lock is lost.
- It needs MySQL 5.7 or MariaDB 10.0.2. In older versions, a second lock releases the first one.

This lock does not solve an uncertain answer from the bank. If charge creation times out, a new try can still create a second charge. That needs a separate decision.
