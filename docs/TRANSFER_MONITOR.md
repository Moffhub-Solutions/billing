# Transfer timeliness monitor

Collections must reach the County Revenue Fund (or TSA) account within a day limit. `Monitoring\TransferMonitor::evaluate(list<AccountMovements>, $asOf, $dayLimit, $warnDaysBefore, $dispatch)` takes, per collection account, the statement credits `[date, amount]` and the total moved out, and returns a `TransferReport`.

Money moves first in, first out, so a late transfer cannot hide an older balance. Per account: collected, moved, outstanding, oldest unmoved date, days outstanding, status `ok`, `warning` (within `warn_days_before` of the limit) or `breach` (older than the limit).

Config `billing.monitoring`: `day_limit` (5), `warn_days_before` (1). The 5 day rule is assumed from the Mandera CPAC FY2024/25 audit finding, not a quoted regulation.

With `dispatch: true` it fires `Events\TransferOverdue` and `Events\TransferWarning` (payload: `AccountTransferStatus`); the host listens to notify. The host builds `AccountMovements` from its statements and settlement instructions.
