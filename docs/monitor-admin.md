# Inventory Monitor in Magento Admin

Open **Stores > Inventory > Inventory Monitor** with the **Manage Inventory Monitoring** permission. You can save a watch for a SKU, website, optional store view, optional customer group and requested quantity, scan one website catalog for inventory anomalies, or use both. Scheduled checks start paused. Enable them to run every five minutes through Magento cron, or choose **Run batch** to process one batch while scheduling is paused.

Use the state filter to find entries that need attention. Matching findings across two checks open an incident. Expand the evidence for any checked entry to compare the latest observation with the prior distinct observation. The **Recheck** action records a new observation. **Acknowledge** records that an open incident has been seen and keeps its checks active. **Remove** deletes the entry and its recorded evidence. A catalog entry may be discovered again during a subsequent scan.

The overview shows freshness for all tracked watches, across all pages and states. It counts checks made within the last 60 minutes, stale checks older than 60 minutes, and entries with no retained check under **Never checked**. It also shows the oldest recorded check in UTC and its age. A missing oldest check means there is no retained timestamp. A recent failed probe counts as a check and appears as a failed observation in the entry. **Last manual or scheduled batch** is the last recorded batch completion from either source. Confirm that Magento cron runs when scheduled checks are enabled and the coverage gap persists. While scheduling is paused, use **Run batch** or re-enable scheduled checks.

With the **MSI Inventory Diagnostics** permission, **Diagnose** opens a fresh product report for that entry's SKU, website, store selection, group and requested quantity. Use that report and the recorded evidence to choose an operational response. Monitoring records observations and incident states.

## When history cannot be read

The monitor keeps the other watches visible. A batch scans past unreadable histories in due order, up to 1,000 candidates. The count covers only unreadable rows encountered while selecting that batch. Follow **Review watch** in the scheduled summary to open the first affected ID. A manual batch includes the count and first ID in its result. Freshness still uses the recorded check timestamp. An unreadable entry can have a recent timestamp.

The affected row hides Recheck and Acknowledge. With diagnosis permission you can still inspect live inventory. Preserve the evidence and investigate the stored record or restore it from a verified backup. If history can be discarded, record the scope first, remove the watch and add it again. Removal deletes saved history and starts a new confirmation window. Normal retention still applies. Grouped incident actions may remain unavailable until damaged evidence is addressed.

## Follow a confirmed incident

Choose **Review incidents** to group stored findings across all monitor pages. Follow a request from [Inventory Incidents](incidents.md) or select its SKU in the monitor. The focused watch page keeps the same ID across rechecks, acknowledgment and changes to the list order. The evidence and history are expanded. **All watches** returns to the global view. A removed or expired watch is reported as unavailable.

**Import watch list** opens a [CSV preview](watchlist.md). Operators with native order view permission can start from [recent demand](demand.md). A comparison operator who can manage watches can also transfer only worse decisions from [Inventory Comparison](comparison.md).

## Check the schedule

Expand **Schedule evidence** to see the last completed, failed or missed `kramkit_msi_monitor` run in Magento's default cron group. The monitor checks whether the latest successful cron completion and the most recent scheduled outcome are each within 15 minutes. **Last scheduled activity** shows the workload, elapsed time, counts and stop reason. A manual batch leaves this evidence unchanged. A successful cron record alone does not establish that products were checked. A paused or busy worker can skip a pass. Check observation ages and the catalog cursor to establish actual progress. The [CLI](monitor-cli.md) can require the schedule check independently of open incidents.

## Host load limit

At the default scope, go to **Stores → Configuration → Catalog → Inventory → MSI Inventory Diagnostics**. Set **Defer Scheduled Checks at Host Load** to a whole number from 1 to 99999. Leave the field blank or set 0 to disable this optional limit. Only administrators with access to Magento's Inventory configuration can change it. Saving the limit does not enable monitoring.

The worker compares the one-minute operating system load average on the cron host to the limit before a scheduled scan. The value counts work on the host and uses different units from CPU utilization. Establish a threshold from observed load during healthy and slow periods. Containers may see host-wide values. A separate cron machine cannot detect contention on a remote database or web server from this metric.

At or above the limit, the worker records **Deferred by the host load limit**. An invalid setting, missing PHP `sys_getloadavg` support or invalid reading produces **Host load check unavailable**. Both outcomes leave checks, progress and the last actual batch timestamp untouched. Retention and the alert flag still run. Manual requests stay available. Review the oldest check if the worker keeps deferring. The next regular tick can resume automatically when the reading falls below the limit.

## Scope and load

Use **Monitor this request** on the product report to keep the selected store view, customer group and quantity. Alternatively, choose these fields on the monitor form. A store view must be active and belong to the selected website. A blank store follows the website's default. A blank group uses Magento's current context. Select group 0 explicitly for guest rules. These choices remain distinct even if they currently produce the same result. A repeated watch for the same catalog SKU, website, store selection, group selection and quantity leaves the existing manual observation intact. If a saved store or group becomes unavailable, the recheck records a failed probe. Converting an automatic observation to a manual watch starts a fresh confirmation window.

- **Manual watches** follow a specific SKU and requested quantity, including ordinary stockouts and quantity restrictions. The limit is 500 entries.
- **Catalog discovery** visits simple, virtual and downloadable products assigned to one website in ascending product ID order. It tests one unit and saves only selected integrity signals, including missing linked items, conflicting stock and source data, unexpected reservation balances or unavailable evidence. Disabled and unassigned products are skipped when their status is known. A normal quantity rejection alone does not trigger discovery. The automatic list has a separate limit of 500 entries.

### Choose a workload

Select **Workload profile** and **Save workload**. A new setup starts with Quiet. Upgrades keep any saved profile. Saving does not run or enable checks. Both **Run batch** and scheduled passes use these ceilings. **Products per batch** can lower the discovery ceiling further.

| Profile | Time budget | Watches | Catalog visits | Fastest possible coverage of 1,000 watches |
|---|---:|---:|---:|---:|
| Quiet (new settings) | 1 second | 20 | 5 | 50 runs, about 250 minutes |
| Balanced | 2 seconds | 100 | 25 | 10 runs, about 50 minutes |
| Extended | 12 seconds | 100 | 500 | 10 runs, about 50 minutes |

The monitor calculates the quickest steady rotation by rounding the number of tracked watches divided by the watch cap up to whole batches, then multiplying by five minutes. It warns if this exceeds the age target even at full capacity. This estimate assumes a working schedule. Catalog checks, slow items, skipped entries, pauses and other work can delay or prevent coverage. Check actual ages before increasing the profile.

**Run batch** requires 10 seconds since the recorded completion of the last manual or scheduled batch. Repeated submissions report the remaining wait immediately. Pause, individual rechecks and settings stay available under their usual locking rules. The automatic schedule keeps its own interval.

Use Quiet on a busy installation with a short priority list. At most 240 watches can be checked in twelve Quiet runs per hour. Watch the oldest check time. Reduce the list or adjust the workload if coverage falls behind. Use Extended only after [measuring the impact](performance.md). A profile affects full batches. Single checks, explicit group rechecks, imports and on-demand reports have separate limits.

A batch starts with unchecked entries and then the least recently checked. When discovery and watches both have work, it normally begins with one catalog visit, then alternates up to four watches and one catalog visit. If a scheduled pass used the entire time budget on catalog work without checking a watch, the next scheduled pass starts with a waiting watch. The default catalog limit is 10. Available time is shared. An operation already running can exceed the deadline. The deadline cannot cancel a database query. The batch stops after three consecutive failed probes. An ordinary out-of-stock decision counts as a successful probe.

**Deferred after three slow checks** means three consecutive scheduled items each took at least 100 ms and work remained. This includes checking the stop flag, running the probe and saving results. A faster item resets the streak. A slow success still counts as a success. Review the oldest check, database waits and other jobs before increasing the workload. There is no automatic retry inside the same pass. Repeated cron entries within 60 seconds of a recorded scheduled completion skip the scan. Manual work remains available.

An active worker owns a non-waiting lock. Other batch requests do not queue. **Pause scheduled checks** remains available during a scheduled pass. The worker checks the stop flag between items. The current item can finish. The cursor is saved with batch progress. An interrupted process can revisit products since its last checkpoint.

The cursor marks the last visited product ID. Reaching the end of a catalog increments the completed count and restarts at the beginning next time. Changing the catalog website resets progress. Existing entries remain until removed or expired. A full automatic list holds the scan at the next new incident until space becomes available. Review the automatic entries if progress stalls.

## Investigate a source or group

Choose **Source changes** to find changes by source code, website and SKU. A focused watch shows its [source history](source-history.md), including changes with no aggregate impact. Operators with diagnosis access can also open [Source Health](source-health.md) to check current thresholds. The monitor retains source codes and a bounded set of per-source quantities and flags with its watch data.

Open **Review incidents** for a [group recheck](recheck.md). Each confirmation records one new reading per selected watch within the batch budget. It leaves automatic monitoring and catalog discovery settings unchanged.

## Incident states and retention

A first signal enters **Verifying**. A second matching set of finding codes opens the incident. Acknowledgment hides that incident from the unacknowledged count. A confirmed change of codes opens a new alert. A first clean reading starts **Recovering** for an established incident. A second resolves it. A failed probe is recorded as a separate signal. Acknowledging a report never changes any quantities.

The role-restricted Admin notification uses a 15-minute cache flag. Monitor actions and the five-minute cron handler refresh it, including while paused. The banner can disappear after a cache flush, an unavailable cache or a missed refresh. An old positive can persist until expiry. Check the live dashboard for the current count. It contains no order numbers or SKUs. There is no outbound delivery. The two module tables hold settings, the catalog cursor, manual subscriptions, automatic incidents, confirmation state and up to two observations per entry. Each observation contains UTC time, inventory metrics and finding codes. Expand **Incident history (UTC)** for up to 12 recent state or finding changes, newest first. Each entry records the check time, resulting state, finding codes, stock ID and observed salable quantity. An acknowledgment uses the last reading. A change in quantity alone updates the comparison and does not add another history event. The monitor excludes customer records, order references, raw reservation metadata and third-party messages.

History events and comparison samples older than 30 days are discarded when the next reading is saved. When cron runs, automatic entries that have stayed clear or resolved for over 24 hours are removed. After 30 days without checks, automatic entries are removed and manual observations are cleared while their subscriptions remain pending. Pausing scans preserves housekeeping. If Magento cron stops, cleanup also stops. **Remove** immediately deletes the selected entry and its evidence.
