# XBoard (shigalin fork)

Admin UI customizations, their endpoints and local test commands are documented in
`docs/en/development/admin-customizations.md`. Read it when reviewing or changing
`resources/js/admin/`, `scripts/customize-admin.php` or the admin endpoints it describes.

The device limit, network handoff and bans span this panel and the node program (`xboard-node`,
usually a sibling directory with its own `AGENTS.md`). Read `docs/en/development/device-limit.md`
from "Cross-node IP changes" on, and the decisions below, when reviewing or changing them.

## Before handoff

Apply the checks below to the behavior affected by the change. During a review, identify gaps
that affect your conclusion. When implementing a change, reuse existing tests and add focused
coverage for gaps that matter. Report any material behavior you could not verify.

1. **Stored data that validation lets through.** List every shape the column can hold: legacy rows, null,
   and JSON that is an object, scalar, boolean or nested value instead of the expected list. Also check
   references to deleted rows. Validation is often loose (`ServerSave` checks only that `group_ids` is
   an array). A malformed row degrades only itself: the list or ranking around it still returns, and the
   row is classified conservatively. Test at least one malformed value of each shape.
2. **Database behavior.** For changes to comparisons, column lengths, JSON, raw SQL, indexes or
   transaction isolation, run the relevant tests on each supported driver whose behavior affects
   the result. Check MySQL 8's accent-insensitive collation and fixed-width columns where relevant
   (`Helper::guid()` fits `v2_user.token`, a `CHAR(32)`). Include PostgreSQL when its integer
   coercion, JSON comparisons or default `READ COMMITTED` isolation matter.
3. **Calendar boundaries.** The app works in UTC+8 calendar days through `date()` and `strtotime`.
   Cover the first and last day of a month, PHP month overflow, browser DST, and calendar dates vs.
   instants. Tests use timestamps relative to a fixed point and pass on any day of the month.
4. **One snapshot.** Read values that must agree (user counters and per-node detail, a total and
   a count) from the same database snapshot. For multiple statements, `Helper::readSnapshot()`
   provides this on SQLite, MySQL and PostgreSQL when it opens the transaction. If a caller already
   opened a transaction, check its isolation level. Under `READ COMMITTED`, a concurrent reset
   can become visible between reads.
5. **Admin list refreshes.** The node list polls every 30 seconds; other queries, including the user
   list, refetch on remount or key change once their data is older than the global 30-second
   `staleTime`. Use stable cell components, key rows by ID, and check the narrow-screen layout. The zh-CN, en-US and ru-RU locales have no
   plural forms, so write count text that reads correctly for any number.
6. **Explicit definitions.** State the unit and meaning in code comments and docs: raw vs. rated
   traffic, bytes vs. characters, what "today", "used" or "admin-only" mean. When the code does not
   settle a definition, ask the user, before choosing how to measure it. If the code measures a
   stand-in (uplink for "in use", an open connection for "a device"), say so and where they differ,
   and look for direct evidence before tuning thresholds on the stand-in.
7. **Review the affected behavior.** On the first review and after a fix, state the outcome that
   must hold. Follow it through the relevant inputs, representations and consumers, including
   unchanged code. Verify it where the user or caller observes it. Apply the same check to any
   new mechanism introduced by the fix.
   A reported example is one instance. Before calling it fixed, search for every reader of the same
   field or evidence, and vary each dimension of the example: node versions and kinds, which device
   acts, address family, limit, timing, list size. Rule out a path or input you found in the code
   with a check or a reference. State a behavior of the node or kernel only after following the path
   production takes to it.
8. **Consumers.** Follow every changed field and query to what consumes it, and exercise that path:
   the admin bundle code that reads a response field (filters, forms), plugin hooks that can rewrite a
   query (`admin.user.fetch.query` may replace the select or alias the table), and other callers of a
   shared parser or helper. Keep added logic outside plugin-adjustable queries.
9. **Access paths.** Subscriptions, incremental sync and group notifications pick nodes with SQL
   `whereJsonContains('group_ids', …)`; full user sync and device bans read `Server::syncGroupIds()`.
   Before changing how any of them reads `group_ids` or user groups, probe each path on HEAD and on
   your change, on SQLite and MySQL, per stored shape. Keep every result that worked on HEAD and
   change only what failed, so no one loses or gains access as a side effect. Let the database compare
   group values with the query the path itself runs (`Server::groupValueMatches()`) instead of
   re-implementing its type coercion in PHP, and check every consumer against that same oracle
   (`GroupIdsConsistencyTest`).
10. **Attribute re-review findings.** Recheck earlier findings and report which are fixed, still
    present or unverified. For a newly reported issue, compare with the previously reviewed version
    before attributing it to the fix. Uncommitted revisions can share the same HEAD, so use the
    earlier diff or a check run on both versions. If the origin cannot be established, say so.
   Group findings by root cause before recommending which to fix, and support "unlikely" with the
   measured cost or a reachable configuration. If a finding overturns something you told the user
   or wrote in the docs, name that statement and correct it.
11. **Time and order between processes.** Date evidence by when it was observed, on one clock, rather
    than by when it arrived. For each threshold, test just before and after it, with the message on
    time, late, reordered, repeated and lost. Where the receiver can drop a message and still report
    success, the sender needs its own way to notice. A decision from several samples is made from the
    set, so that every order of arrival gives the same result: test all permutations, with samples that
    differ. Evidence counts under the conditions it was gathered under (limit, pairing); start over when
    they change, in every form in which it is kept. A time converted between clocks carries an error; compare the worst case. Once such
    rules have several conditions, write them down directly in a test and compare random cases. Two periodic tasks with the same period can
    collide every time. Derive each timeout from the measured worst case of what it waits for, and
    record that source next to the number.
12. **Long-lived processes.** `ws-server` and the Octane workers keep state between messages;
    `App\Support\Setting` is cached for the lifetime of its container scope. Test a change made by
    another process, through the long-lived process. Run integration checks with WebSocket enabled:
    it is a separate entrance, where the request middleware that trims strings and empties values
    does not run, so test malformed values on both.
13. **Caps and batches.** For every cap, test the cap, one more and several times it, and say what
    happens to the rest. If several nodes work on overlapping lists, give them different lists: a
    shared item must not depend on its position or on the time the items before it take. After
    simplifying a query, count its reads again. Bound anything that multiplies over nodes, IPs or
    samples, and measure it at large limits. After making something asynchronous, look for the load
    that waiting used to limit, and compare CPU and refusals with the version before under the same load.
14. **State that can be entered can be left.** For each new flag, cache or mode, cover what already
    existed when it was entered (open connections, stored rows, queued reports) and every way out of
    it, including an answer that shows it was entered by mistake. A missing record (expired,
    reconnected, unreadable) is not a report that something ended.
15. **Evidence that can fail.** A probe or regression test counts once it fails on the version with
    the defect and passes on a healthy case. An assertion that something did not happen needs a
    control showing that the test would have noticed it, and that its setup reached the code. Run
    the full suite when a signature or shared helper changes. Start mutation checks from a green run, and
    read a compile error, or a mutation that no longer matches the code, as neither caught nor survived.
    List the skipped tests of every run: a skipped test is one that did not run. Call a failure pre-existing only after it
    fails the same way on a clean HEAD in a writable checkout: a read-only mount alone fails the
    email migration tests. For an intermittent failure, repeat both versions under the same load.

## Integration checks with real nodes

- Build both sides from the trees under review, and run the scenario on the version before the fix
  as well. Cover the mixed setups that exist: node versions, both kernels, plain TCP, CDN or UDP.
- Give every container a fixed IP, because a freed one is reused at once, and every scenario its own
  account. Wait at least 75 seconds after killing a client, or its half-open connection still counts.
- Give runs that can overlap their own container names and their own new directories, and remove all
  containers of a run before the next: a name conflict makes the whole run invalid.
- When a result is unexpected, find its cause before explaining it. It has been the setup several
  times, and a defect several times.

## Device-limit decisions

Made or accepted by the user. Quote them when a review raises the point again; changing one is the user's call.

- A limit of N means N connected devices, whether or not they send anything. An IPv4 and an IPv6
  address are one device. A newcomer takes precedence over the device it replaces.
- With a limit of 2 or more, devices already online may go on opening connections while another one
  moves, which lets the network left behind do so too. Three that stay connected are banned as before.
- On a single node a new IP that does not fit takes the place of an earlier one, without a ban:
  with a limit of 2 or more, of the one that sent data or connected the longest ago. A limit of N
  allows 2N replacements of each address family on a node within 60 seconds, two network changes;
  the next is a ban. Devices beyond a larger limit that rarely open connections are then found
  later or not at all, but still replace each other. Only a conflict across nodes gets a handoff.
  (Before 2026-11-30 a limit exceeded on a single node banned at once. Until 2026-12-01 the third
  replacement was a ban with any limit, which hit dual-stack devices and limits of 2 and more.)
- The panel is always the newest part: an old panel with a newer node does not occur. A panel and
  nodes that change the `device_handoff_v1` messages are released together.
- Nodes without handoff keep their own rules, including bans they start themselves while a device of
  the account changes networks. The panel does not hide IPs from them.
- A legacy node is judged by dropping the user briefly, by continued uplink, and by the 20-minute
  residual time. One of two address families disappearing there is not a departure.
- If the panel takes more than about 25 seconds for a legacy node's traffic report and the response
  is lost, a single device that moved can be banned. Left as is: it needs a legacy node, and waiting
  longer would find sharing later. Two reports with the same uplink find it one report later.
- A client that lost its network gives up its place after about 45 seconds, and its connections are
  closed after five minutes. 45 seconds was rejected as too short for closing them.
- A second violation while the panel is unreachable replaces the first, and its ban counts from it.
- A second device that repeatedly takes another IP before the connected-client check at about
  95 seconds can escape that check. A phone alternating between Wi-Fi and mobile data looks the same.
- Bans last `device_ban_minutes`, 5 by default. A node whose clock is ahead by more than a whole ban
  can get one punished twice; left as is. The user list shows the status; there is no ban history.

## Reporting

- Lead with what the user or their customers would notice, in plain Chinese: who is banned or not,
  after how long, under which setup.
- Keep defects, test gaps and accepted limits apart. A mutation that no test caught is a test gap:
  say that the code was right and whether a test was added.
- Say when a number is measured, simulated or derived. Without production data, describe what
  triggers a case instead of estimating how often it happens.
- When a fix differs from the one proposed, say so and why.

## Commits

Split commits so that each stands on its own: run its tests, and compare the final tree with the
working tree from before the split. The local shell is zsh, which does not split unquoted variables,
so put multi-path commands in a `bash` script and check the file list of each commit.
