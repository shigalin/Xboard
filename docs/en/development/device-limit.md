# Online Device Limit Design

## Overview

This document describes the design and implementation of the online device limit feature in Xboard.

## Design Goals

1. Accurate Control
   - Precise counting of online devices
   - Real-time monitoring of device status
   - Accurate device identification

2. Performance Optimization
   - Minimal impact on system performance
   - Efficient device tracking
   - Optimized resource usage

3. User Experience
   - Smooth connection experience
   - Clear error messages
   - Graceful handling of limit exceeded cases

## Implementation Details

### 1. Device Identification

#### Device ID Generation
```php
public function generateDeviceId($user, $request) {
    return md5(
        $user->id . 
        $request->header('User-Agent') . 
        $request->ip()
    );
}
```

#### Device Information Storage
```php
[
    'device_id' => 'unique_device_hash',
    'user_id' => 123,
    'ip' => '192.168.1.1',
    'user_agent' => 'Mozilla/5.0...',
    'last_active' => '2024-03-21 10:00:00'
]
```

### 2. Connection Management

#### Connection Check
```php
public function checkDeviceLimit($user, $deviceId) {
    $onlineDevices = $this->getOnlineDevices($user->id);
    
    if (count($onlineDevices) >= $user->device_limit) {
        if (!in_array($deviceId, $onlineDevices)) {
            throw new DeviceLimitExceededException();
        }
    }
    
    return true;
}
```

#### Device Status Update
```php
public function updateDeviceStatus($userId, $deviceId) {
    Redis::hset(
        "user:{$userId}:devices",
        $deviceId,
        json_encode([
            'last_active' => now(),
            'status' => 'online'
        ])
    );
}
```

### 3. Cleanup Mechanism

#### Inactive Device Cleanup
```php
public function cleanupInactiveDevices() {
    $inactiveThreshold = now()->subMinutes(30);
    
    foreach ($this->getUsers() as $user) {
        $devices = $this->getOnlineDevices($user->id);
        
        foreach ($devices as $deviceId => $info) {
            if ($info['last_active'] < $inactiveThreshold) {
                $this->removeDevice($user->id, $deviceId);
            }
        }
    }
}
```

## Error Handling

### Error Types
1. Device Limit Exceeded
   ```php
   class DeviceLimitExceededException extends Exception {
       protected $message = 'Device limit exceeded';
       protected $code = 4001;
   }
   ```

2. Invalid Device
   ```php
   class InvalidDeviceException extends Exception {
       protected $message = 'Invalid device';
       protected $code = 4002;
   }
   ```

### Error Messages
```php
return [
    'device_limit_exceeded' => 'Maximum number of devices reached',
    'invalid_device' => 'Device not recognized',
    'device_expired' => 'Device session expired'
];
```

## Performance Considerations

1. Cache Strategy
   - Use Redis for device tracking
   - Implement cache expiration
   - Optimize cache structure

2. Database Operations
   - Minimize database queries
   - Use batch operations
   - Implement query optimization

3. Memory Management
   - Efficient data structure
   - Regular cleanup of expired data
   - Memory usage monitoring

## Security Measures

1. Device Verification
   - Validate device information
   - Check for suspicious patterns
   - Implement rate limiting

2. Data Protection
   - Encrypt sensitive information
   - Implement access control
   - Regular security audits

## Future Improvements

1. Enhanced Features
   - Device management interface
   - Device activity history
   - Custom device names

2. Performance Optimization
   - Improved caching strategy
   - Better cleanup mechanism
   - Reduced memory usage

3. Security Enhancements
   - Advanced device fingerprinting
   - Fraud detection
   - Improved encryption

## Cross-node IP changes

Nodes and the panel negotiate device handoff support during the handshake. A node in
machine mode also starts if its handshake fails. Until a handshake succeeds it enforces
the local device limit, and holds back device snapshots so the panel does not treat it
as a legacy node. It repeats the handshake after 5 seconds, doubling the delay up to a
minute. A successful handshake starts reporting immediately, so connections opened
in the meantime enter the same review as other connections.
When the local IP count fits the limit but a panel snapshot contains a conflicting
IP, the incoming node requests a handoff. The panel allows at most one additional
IP per account two seconds after the request if the conflict is still unresolved.
The slot belongs to the IP, not the node: the same new IP shares one two-second wait
on every handoff node and keeps the slot while any node reports it, so one device can
use several nodes after changing networks. An IPv4 and an IPv6 address count as one
device, so the slot also takes one address of the other family if that does not raise
the count. An address is not taken if a node reports it, or asks for it, while holding
other addresses of the account but not the newcomer's, because it is then the earlier
device's. An earlier device's address that no node has reported, requested on a node
where that device has no connection, cannot be told apart and is taken. Either address
of the slot in use means the newcomer is, so using only one of them does not hide
sharing. A cleared old IP frees an ordinary slot
immediately. The newcomer takes
precedence: with a limit of 1, once it is admitted, new connections from the earlier IP are denied
without a ban. With a larger limit the panel cannot tell which IP was left, and another
device of the account has nothing to do with the change, so every IP that a node reports
or has connected may go on opening connections. A device too many is then found by the
checks. Existing connections stay open, except on a legacy node (see below). That includes
the other streams of a Mux connection of which one is refused. Xray reads a Mux
connection in order, so while the panel decides about a new stream that already carries
data, at most three seconds, the others' uplink waits. An IP that would raise the count
more than one above the limit is denied without a reservation, and the panel wakes
the reporting nodes, at most once every two seconds, to clear stale IPs. Once the
newcomer's IP is reported and the count fits the limit, the move is complete and
the next IP change can start without waiting for a node to answer a check.

A limit of N means at most N devices are connected. A device that is connected counts
whether or not it sends anything, so a connected newcomer keeps its slot. Where a node
cannot tell whether the newcomer is connected (see below), a device can return to its
earlier network while connections on both are still open: if the newcomer's addresses
sent no client data for 60 seconds, and every node holding them answered a check within
45 seconds, another IP that is already reported takes over the slot after the same
two-second wait and becomes the newcomer.

On a single node no handoff is needed. A new IP that does not fit the limit there
takes the place of an earlier one: the node closes that IP's connections and admits
the newcomer, without a ban. A phone that changed networks and returns to the same
node needs this, because it cannot close the connections it left behind, and until
their client is found to be away, 45 to 75 seconds later, they look like a second
device. Nothing has to be known about the earlier client, so this holds for every
protocol. Only addresses of the newcomer's family give way, so the other address of
a dual-stack device stays. With a limit of 2 or more the node cannot tell which
device the newcomer replaces. It takes the place of the IP whose client sent data,
or connected, the longest ago. That is a stand-in for the device that is gone: one
that only receives, such as a download, can be the one replaced while the
connections a phone left behind are newer. Its next connection then replaces those.
Devices in use at the same time take each other's place with every connection they
open, devices that fit the limit only when one of them changes networks, so too many
replacements are a ban. What is counted is an IP, not a device, and one network change
can be several replacements. Both addresses of a dual-stack device move, so IPv4 and
IPv6 are counted separately. And the IP replaced can belong to a device still in use,
which then replaces the next one, until the IP left behind is replaced: up to as many
replacements as the limit. A limit of N therefore allows 2N replacements of each
address family on a node within 60 seconds, which is two network changes, and the next
is a ban. With a limit of 1 that is the third. Devices beyond a larger limit that
rarely open connections replace each other without being banned. Replacements are
counted per node, when the newcomer is admitted, and for 60 seconds also if every
connection closed meanwhile. The earlier connections are closed only then: if
another node reports an IP as well, the node asks the panel as above, leaves the
replaced IP out of the local IPs it sends, and a refusal costs the earlier device
nothing. A node without a handoff panel replaces in the same way. Legacy nodes ban
at once, as before.

A limit change starts a new replacement window and invalidates earlier approvals.
After a decrease, an IP already connected on the node keeps its place when admitted,
and closing excess IPs then does not count as a replacement. If existing addresses of
the other family exceed the new limit, the node refuses a new IP until that family fits
again, without a ban. An XUDP session the new IP tried to continue stays open where it
is, and a refused stream of a Mux connection does not end the others. An answer that has IPs of
this node closed, for a replacement or after a decrease, counts only if the IPs that
stay open are the ones it was asked about and no remote IP appeared, or left and
returned, during the wait. Otherwise the node asks again. If nothing needs closing,
the other address of a device may appear without a new request when it does not
raise the approved combined count. For an address first seen on another node,
the approval must identify it as the companion. A new competing IP, a returned
remote address or a higher count requires a fresh answer. This still applies
if REST has answered the handoff while WebSocket is disconnected. Ordinary
connections admitted without a panel request use only local limits then.

Near the end of the two-second wait, the node can send one overlapping request
when both answers are expected within the deadline. The panel orders the
decisions under the account lock. If both requests started, the node uses the
newer decision. A lock-busy reply's retry delay applies unless that round supplied
a newer evaluated decision. If one terminal reply was lost the node asks alone
again. If both requests fail the admission returns an error. The node stops
waiting after three seconds. A timeout refuses only the incoming connection.

A node sends one request for connections that ask the same question (user, IP and
the node's other local IPs) and gives them all the answer. A connection that
closes does not cancel the request for the others. Once approved, a connection still
has to fit the current local limit. A stricter limit requires a fresh panel decision
if the current snapshot still conflicts. An approval lets the IP open
more connections on that node without asking again while it has one open, the
combined count has not grown, and the panel lists no IP that was unknown when
the request started, except the node's own IPs and a confirmed companion that
has not left the snapshot. An IP that leaves the snapshot and returns is unknown
again, so the node asks the panel and a newer device's precedence takes effect
there too. Once a remote departure record for the account has been discarded,
a cached approval older than that record may need one more check if a new local
IP is then reported remotely. This also applies if the discarded record was
for a different IP on the account. A user can have eight requests under way on a
node, and one more for each device of the limit. Further connections are refused at once,
without a ban. A request that was not approved keeps its place for a second, and
connections that ask the same get its answer for that time unless the node learns of
other IPs meanwhile. This bounds what one account can cost the panel with connections
from many addresses. An XUDP session that goes on over another connection from the same
IP is not asked about. If it goes on from another IP and is refused, Xray ends the Mux
connection it was to go on over.

The panel requests live IPs from the reporting nodes. A WebSocket notification
wakes the node's review worker, and REST polling every 30 seconds covers
disconnected WebSocket clients. Each check in the response carries `next_ms`, the
time until the next instant at which every node checks that user: 7 and 17 seconds
after the request, then 65 seconds and every 30 seconds from there. A node answers
with its open IPs and, for each that sent client data, how long ago (`idle_ms`).
Downlink, TCP keepalives and data sent to a dead connection are not client data.
Independent node sequences protect each user's live set from late periodic reports.
An accepted sequenced device report also renews the node's `device_handoff_v1`
capability when it advertises support. This covers both REST and WebSocket, so the
panel can still recognize a current node if its check endpoint is temporarily down.

The response lists all of the node's users under review and the panel's time (`now_ms`).
`check` is the number of the check that takes place, from half a second before its instant
to 4.5 seconds after it, and `asked` means that the panel asked the nodes about the user
in the last five seconds. At its timer a node answers about the users with a check, once
per check; when it is woken, also about those asked for, at most every two seconds, and
those it just admitted; at its regular poll, about all. If the request for the list fails,
the node makes up for it a second later, then after 2, 4, 8, 16 and at most 32 seconds.
Instants less than a second apart are answered together, and a node follows
wakes at most every 0.2 seconds. It reads the connections of these users at once and
sends the answers in requests of at most 128 users without waiting for them before the
next check. At most 32 requests run at once per node and up to four carry the same
sample. Each carries the sample's time by the panel's clock, `sampled_ms` at the earliest
and up to `sampled_error_ms` later, which is
how long the request for the list and the reading took. The panel dates everything in an answer by `sampled_ms`, not by its
arrival, including the observation of the IPs. A sample was taken before its answer
arrived, whatever it says. A slow or failed request only occupies one of the
sample's four workers for up to three seconds. If the panel remains slow across
all workers, queued batches can still miss the evidence deadline.

A sample belongs to the check during which it was certainly taken, or to none; the first
check is at 65 seconds. An answer about a check that ended more than 45 seconds ago is too
late. A mixed proof uses four consecutive checks. The panel keeps its first check until
the check after the fourth can no longer deliver uplink belonging to the fourth.
Samples are ranked by their observation time when a check reaches its sample cap.
Everything starts over
when the panel sees another device limit or a second address joins the newcomer's: the
checks, the latest activity of each IP and the uplink of legacy nodes are forgotten, and
only samples, client data and observations from after that count. If the panel sees that
the account has no limit any more, the review ends, and a limit set again starts from
nothing. If a device report with a
later sequence overtook an answer, the report's IPs stand, but the answer still counts as
evidence about those of them that it names.
`next_ms` counts from the response, however long the answers take. The `checks` in the
response to answers are always empty.

The answer also lists the open IPs whose clients are known to be connected (`live`).
On Linux the node asks the kernel, through `sock_diag`, how long ago the client of each
TCP connection on the node's ports last acknowledged anything. A connection is
identified by the node's port and the client's address and port, so connections that
drain on an earlier port after a change are still recognized: a change of the port, or
of the transport from or to plain TCP, replaces the kernel instance, and the earlier one
keeps its own. Nothing is known about a client that is connected to several addresses of
the node from one port. The generated TCP listeners send keepalives after 30 idle
seconds and then every 10 seconds. Mieru's TCP listener uses the Go runtime's defaults.
A client that answered within 45 seconds is
connected. The client's system answers, so a phone that is asleep or an app in the
background is connected too. A client that has been silent longer, with at least two
unanswered keepalives or retransmissions, is away. It may only have lost its network for
a while, so its connection stays open, but from the node's next check, at most 30 seconds
later, the connection no longer holds its IP: the IP is not reported, does not count
towards the limit and is not in `live`. The node notices within 30 seconds that a client
returned. Until then what it sends is not counted. If its IP still fits the user's
current limit, on the node and with the panel snapshot, the connection goes on and holds
the IP again. Nodes request source information with `device_sources_v1=1` in REST
device reads and the WebSocket connection URL. The snapshot's `local_only` identifies
the IPs reported only by the receiving node. Its own connection state replaces those
entries for admission and return checks. An IP also reported by another node remains
in the count.
A snapshot without `local_only` provides no source evidence, so any IP it lists may
belong to another node. If an expanded WebSocket snapshot would exceed the available
send buffer or the client's 10 MiB message limit, the panel instead asks the node to
fetch the full snapshot over REST (`fetch_devices`). A node keeps one fetch in flight
and coalesces hints that arrive meanwhile into a follow-up. It ignores a REST response
if a newer full WebSocket snapshot supersedes it. A hint rejected by a full send buffer
is tried again by the panel's snapshot timer.
Each check uses one revision of the user limits. Clients that left are dealt with before
those that returned, and of these the one whose connection is newest takes a place first.
Otherwise another device took the place meanwhile, and the node closes the connection
without a ban. The same goes for an away connection that the kernel no longer lists as
established, about which nothing is known. It is closed once the client has been silent for
five minutes. The kernels do not close it earlier: Xray
listeners have a TCP user timeout of five minutes, and the generated sing-box TCP
listeners send 27 probes (`tcp_keep_alive_count` of the fork). Mieru's TCP listener closes
it after about two and a half minutes.

From the check at 95 seconds on, the panel can use connected clients as evidence.
Within a round it combines observations whose time ranges have a common instant.
When the readings are staggered, an IP counts towards that proof only if the same
node also saw it connected in the preceding round. Continuous sharing can still be
confirmed at 95 seconds using observations from the 65-second round. A single
staggered round cannot by itself turn a return to an earlier network into a ban.
A node's samples are alternatives. At most 16 timed samples per node and 64
combinations per step are kept. By 90
seconds an earlier network has closed (Android keeps it for 30 seconds by default) and a
client that is gone has been noticed.

A new newcomer restarts the time, and with it all checks, because the device can have moved
again. An IP that no node reports yet may never connect, so it does not if other IPs
already exceed the limit: only an address that does not raise the count gets that far, so
it cannot get the device banned that it belongs to. A node whose snapshot does not list
the conflict yet admits a second move without asking. If a report or an answer of a
handoff node then names an IP that is new to the review, raises the count and exceeds the
limit, the time restarts as well. An IP that was seen before or the other address of a
device does not restart it, nor does any after the first 1,024 IPs. A
device that disconnects and takes another address before 95 seconds have passed, over and
over, is therefore not found while a second one stays connected: a phone that alternates
between Wi-Fi and mobile data looks the same.

Nothing is known about the client, and `live` omits the IP, when:

- the client connects through a relay that sends PROXY headers, or a CDN. The TCP
  connection is the relay's, under another address;
- the transport is not plain TCP (WebSocket, gRPC, HTTPUpgrade, XHTTP), because it can
  run through a CDN;
- the protocol or the flow uses UDP underneath: Hysteria, TUIC, Mieru with UDP
  transport, or native Shadowsocks or SOCKS UDP. What the client sends through the
  tunnel does not matter: UDP carried by VMess, VLESS, Trojan, AnyTLS, Snell, Mieru with
  TCP transport, by Xray over TCP, or by sing-box's Shadowsocks and SOCKS UDP-over-TCP,
  is tied to its TCP connection. Naive is left out because it serves HTTP/2 and HTTP/3
  together;
- an XUDP flow outlives the connection that carried it, or the node cannot read socket
  diagnostics;
- the TCP client has closed its write side. The server cannot tell from that state
  alone whether the client can still receive data or has closed the connection.

At a node with child nodes, a relay without PROXY headers looks like a client and
stays connected after the client is gone. The panel uses only the IPs also reported
in `proxy_live` for such a node, and only while the node has PROXY headers configured
(`acceptProxyProtocol` or `proxyProtocolTrustedIPs`). Each of those IPs has a live
connection on a listener that actually enabled the headers. This applies to both
the active listener and listeners still draining from an earlier configuration.
A relay that is not configured as a child node cannot be recognized, so a network
change behind one is banned like sharing.

For these IPs client data counts instead. Data belongs to one check by its own time: sent
after the check before it ended and before it ends itself, for the first check more than
35 seconds after the request. Data whose time is too uncertain to tell belongs to none.
Uplink alone must exceed the limit in two consecutive checks. When the proof needs
both uplink and connected clients, the same uplink IPs must send data and the same
connected IPs must be observed on their respective nodes in four consecutive checks.
This allows the old network to remain available for 30 seconds and its last ACK to
count for another 45 seconds. Even the latest sample of the first check and the
earliest of the fourth are 85 seconds apart. With data from the first check at
65 seconds, the fourth is at 155 seconds. Missing a required observation delays
confirmation. Each node contributes only sets of IPs seen together in one sample
in each round. At every intersection step the largest 16 different sets are kept,
so additional alternatives can be missed. Devices that are never
active in the same check are not banned. Nor is sharing found over a node whose requests
take so long, about two seconds, that its samples miss the checks. An unanswered check leaves the authorized IP connected. If the old node
stops reporting, its IP ages out 300 seconds after the last observation.

Answers for one user are serialized by a lock. The panel retries contended answers
for up to one second per request and then returns 503. On a 503 or incomplete response,
the node can submit the same batch once more within its original three-second budget.
The sample time and sequences stay the same. If the budget expires, later checks
can still provide evidence. A stored review that cannot be read counts as none and affects no other
user. Answers are validated one by one: a malformed one, or one with more
than 4,096 IPs, is left out without losing the other users' answers. A report that cannot take the lock is checked again on the next
report.

Nodes with and without the protocol can serve the same account. A move to a handoff
node is handled as above whichever node held the earlier IP. A legacy node keeps its
own rules: it rejects and reports any new connection that exceeds the limit in its
latest panel snapshot, including a new connection from the earlier IP after a move
away, and one from another device of the account while an IP left behind on a handoff
node still counts. Moves to a legacy node therefore have no handoff, and the panel bans as before
when a legacy node reports a conflicting IP that it did not report when the conflict
began.

An IP that a legacy node only keeps reporting means an open connection, not a device
in use: a dead idle connection can remain for 300 to 600 seconds with Xray and 975
with sing-box. The panel's recheck does not ban it. Instead, once an IP that is
connected or active on a handoff node conflicts with it, the panel has the legacy node drop the
user and refuse it for 60 seconds, or 120 seconds without a WebSocket, because such
a node polls its bans once a minute. This uses the node's `device_bans` format for
that node only. It is not an account ban, and the panel does not log it as one; it
writes an `info` entry, `[DeviceHandoff] Legacy node asked to drop a user`.

- A dead connection disappears from the node's next report, and the conflict ends.
- A device still in use reconnects. The node rejects it against the panel snapshot,
  or the panel bans it when the node reports the IP again.

The panel bans a returning IP only if a report without it arrived in between, so a
disconnect that never took effect, for example on a node whose clock is more than
the disconnect ahead, cannot cause a ban. It is retried 60 seconds after it ends, at
most three times per conflict. Losing the node's records without a report, through a
WebSocket reconnect or expiry, does not count as a disappearance either; the review
then stays open until a full report of the node leaves the user out, also if the panel
had nothing left to remove, or 1,200 seconds pass, and admissions and
reports in between keep the node's IPs from the start of the conflict. The legacy nodes whose IPs
of the user were all reported when the conflict began must hold a single device between
them, the count must fit the limit without them, and that device must exceed the limit
together with the IPs in use on handoff nodes, where the newcomer's IPv4 and IPv6 address
are in use together. Otherwise nothing is disconnected,
so another device of the account is not interrupted, whichever of these nodes it uses.
A device that moved between two handoff nodes was active on its earlier IP shortly
before, so apart from the newcomer's, an IP is in use only if it sent client data more
than 35 seconds after the request, or its client is connected 90 seconds after it, and
that was at most 120 seconds ago. If the handoff nodes hold a single device, any activity
in the last 120 seconds counts. A new newcomer starts this over.
A dead connection then ends by its own timeout, and sharing is found by the signals
below.

Two further signals ban whichever node triggers them:

- Continued uplink. Traffic reports from a legacy node are considered from 35
  seconds after the conflict begins. The first with uplink (raw bytes above zero)
  marks the start of an interval; the next, at most the larger of 180 seconds and
  three push intervals later, bans if enough IPs in use on handoff nodes, as defined
  above, exceed the limit together with one device on the legacy node.
  With the default 60-second push interval this takes at most about 155 seconds of
  continuous use. An IP on a handoff node whose client is connected counts as active.
  Traffic is per user, so if any of the node's IPs would fit the
  limit, this signal does not ban. A node that did not get the panel's response reports
  the same traffic again, so a report with exactly the uplink of the node's last one
  during the conflict, counted or not, shows no new uplink. A downlink-only report ends
  that comparison without itself counting as uplink. Equal consecutive uplink can delay
  detection until a different total arrives. If the earlier evidence has aged out, the
  different total starts a new interval. The residual-time check remains available.
- Residual time. If the count still exceeds the limit using only IPs observed at
  least 1,200 seconds after the conflict began, and a legacy node reports one of
  them, the next handoff answer bans.

A node counts as running the
protocol for 600 seconds after it last advertised support in a handshake or called
`device-handoff`. A handshake without support ends that status.

## Device ban log

The panel attempts to write one `warning` entry, `[DeviceBan] Device ban started`,
for each new ban. An active ban produces no additional start entry. The panel
continues processing bans and sending them to connected nodes if its Laravel log
channel fails, including when WebSocket debug logging is enabled.

A ban lasts as long as the panel setting `device_ban_minutes` (1 to 1440 minutes, 5
by default; any other stored value means the default). Admins change it in the node
settings. Changes apply to new bans, including those the WebSocket process starts: it
reads the settings anew for each connection and message. The `device-bans` response sends it to nodes as
`device_ban_duration_ms`; they read it at startup and every minute, and use it for the
bans they start themselves. Without a value, for example before the first response, a
node uses 5 minutes.

A node reports its ban with the end and the duration it used. The panel counts its own
setting from the violation, so a node that has not yet received a change still results
in the right ban. While the panel cannot be reached, a node keeps reporting a ban for
24 hours, the longest setting, even after its own has ended, because the setting may
have become longer. If the panel does not turn a report into an active ban, the node's
own ban ends by the panel's current setting, and after five minutes at the latest. The
panel keeps the end of a ban for another 24 hours, so a late report of a violation from
before that end does not start a second ban. Legacy nodes send no duration: their own bans last three minutes, and
the panel keeps the earlier of that and its setting. Violations from before the panel
first answered are queued as well, if its first `device-bans` request failed. If it then
turns out to have no such endpoint, the node returns to its own cooldown.

The user list in the admin shows the end of an active ban (`device_ban_until` in
`user/fetch`, Unix seconds or null) next to the device count until it passes. Dropping a
user from a single legacy node is not a ban and is not shown.

| Field | Meaning |
| --- | --- |
| `user_id` | Banned user |
| `source` | `panel`: the panel detected a combined count above `device_limit` while processing an online-device report, a handoff answer or a legacy node's traffic report. `node`: a node reported that it banned the account: after too many replacements on it within 60 seconds (see above), or, without a handoff, when an incoming connection exceeded the limit together with the panel snapshot. A legacy node reports every incoming connection that exceeded the limit. |
| `node_id` | Node whose device or traffic report started the ban, or whose request or report opened the review that confirmed it |
| `until`, `until_ms` | End of the ban, as application-timezone time and Unix milliseconds |
| `device_limit`, `device_count`, `ips` | `panel` only: the limit, the counted devices (the larger of distinct IPv4 and distinct IPv6 addresses) and the IPs counted: those reported within the last 300 seconds and not before an earlier ban ended. A ban confirmed by uplink lists the IPs active on handoff nodes and, for a legacy node's traffic report, that node's IPs; one from the residual time lists the IPs observed after it |

A node's device check can combine its local connection IPs, a recent panel
snapshot and the incoming IP. Several exit IPs, such as those from a `dialer-proxy`
group, can therefore trigger either source: on one node they take each other's
place until there are too many replacements, across nodes the count exceeds the limit.

## Conclusion

This design provides a robust and efficient solution for managing online device limits while maintaining good performance and user experience. Regular monitoring and updates will ensure the system remains effective and secure.
