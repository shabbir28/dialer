# SIP trunks, node capacity and dialplan previews

The Laravel application stores organization-specific plans in PostgreSQL. The operator can rehearse where a synthetic extension would route using a server profile, trunk profile and dialplan entry. A preview reads those records and returns a decision without reserving capacity. Native SIP registration, call origination, conference control and deployment remain operator-owned.

## Try a three-way route

1. In **Outbound → Load Balancing → Server inventory**, add a server with code `NORTH`. Return to **Load Balancing** and create a ready node profile for that server. Choose Asterisk 22, PJSIP, group 7, host `north.example.test`, port 5060, capacity 30, occupied 5 and reserved 2.
2. In **Outbound → SIP Trunks**, add a carrier with code `PRIMARY`. In **SIP Trunk Profiles**, select that asset, group 7, PJSIP, FreeSWITCH Sofia, `carrier.example.test`, port 5060 and UDP. Choose IP allowlist, PCMU, RFC4733 and RTP. Enable three-way bridging and enter a limit of 8 with 1 occupied. These are synthetic settings. Credentials belong in operator-managed secret storage.
3. In **Settings → Custom Dialplans**, create an enabled entry for context `office`, pattern `_8NX`, priority 1, group 7 and a three-way bridge. In **Route simulation**, enter `office`, extension `820` and sequence 0. The example consumes 3 modeled node channels and 2 trunk channels. The result shows 20 node channels and 5 trunk channels left.
4. To exercise OpenSIPS, expand **Peer settings and OpenSIPS sample** and paste the two fixture lines below. Run the preview again. A snapshot with less than two available dialogs on this destination excludes the node for this bridge.

```text
Destination:: sip:north.example.test:5060 id=1 enabled=yes auto-re=on
Resource:: dialogs max=40 load=8
```

## Capacity and rotation

The model assumes one local participant and one or two external participants on the selected trunk. Each participant uses one node channel. Each external participant uses one trunk channel and, for the optional proxy check, one dialog on the selected OpenSIPS destination. Real call topologies can have additional legs.

Node headroom equals the configured channel limit minus occupied and reserved channels, floored at zero. A missing occupancy reading, a draining or offline profile, or an archived asset excludes that resource. A reported occupancy of zero is valid. For a supplied snapshot the planner also requires an enabled destination and free capacity in the operator-defined `dialogs` resource. It reads the OpenSIPS 3.6 `lb_list` text format locally. The sample's free dialogs are reported before the rehearsal. [OpenSIPS load balancer and MI output](https://docs.opensips.org/manual/3-6/modules/load_balancer/)

Within the first matching enabled entry, the planner chooses the compatible node that fits the most additional bridges. Ties use node headroom and then inventory code. Eligible trunks are ordered by creation ID. Rotation sequence 0 selects the first, 1 the next, wrapping at the end. Repeating a preview with identical records and inputs returns the same result. Contexts are organization-specific. Lower numeric priority wins among matching patterns, then the older entry. The supported digit-pattern subset accepts literals, X, Z, N and a trailing dot. The interface accepts structured entries only. Compliance eligibility is a separate prerequisite for any future execution.

Each ready trunk can restrict the dialed prefix and match conditions on synthetic phone state, area code and line type. Every condition must pass. A missing lead fact excludes the trunk even for a negative comparison. The preview continues with eligible trunks in the same destination group. The SIP Trunks register's Test call preview shows the selected trunk's decision, known free profile capacity and digits after the tech prefix. Its lifecycle and header settings are local. [Preview contract](../../backend/resources/openapi/modules/telephony-preview.json)

The optional campaign input selects an active published campaign revision and the manual, auto-dial or transfer trunk role. An eligible preferred trunk takes priority over rotation. If the configured choice is unavailable, rotation uses the remaining eligible group members. Campaign selection and routing return an ordered decision trace. [Reference comparison](../MORPHEUS_ROUTING_COMPARISON.md)

## Compatibility and open verification

| Component | Supported local configuration | Verification still needed on operator equipment |
|---|---|---|
| Asterisk 22 | PJSIP | Installed modules, actual signaling and media |
| Asterisk 20 | PJSIP or legacy chan_sip | Confirm the optional legacy module is present on the selected build |
| Remote SIP providers | Asterisk PJSIP or chan_sip, FreeSWITCH Sofia, Go-based and other SIP peers | Per-peer registration or IP authentication, negotiated codec, DTMF, TLS identity and bidirectional media |
| OpenSIPS | Offline load-balancer sample matched by SIP host and port | Approved read-only adapter, sample timestamps, resource names and destination mapping for the actual installation |
| PostgreSQL | Laravel profiles, revisions and audit data in the existing application schema | Any operator-owned Asterisk CDR integration, least-privilege role and separate CDR storage |

A legacy provider can be modeled behind a local PJSIP trunk. The remote peer's implementation language or driver label alone cannot establish interoperability. Optional peer settings in a preview filter trunks for the offered transport, codec, media security and DTMF. Upstream removed chan_sip in Asterisk 21. Asterisk offers a PostgreSQL CDR backend when the appropriate module is built and configured. [Asterisk SIP driver guidance](https://docs.asterisk.org/Configuration/Channel-Drivers/SIP/Configuring-chan_sip/) · [Asterisk PostgreSQL CDR backend](https://docs.asterisk.org/Configuration/Reporting/Call-Detail-Records-CDR/CDR-Storage-Backends/PostgreSQL-CDR-Backend/) · [FreeSWITCH SIP profiles](https://developer.signalwire.com/freeswitch/users-and-endpoints/sip-profiles/)

Actual concurrent channels and sustainable load per physical server remain unmeasured. Sizing needs an approved isolated benchmark with the intended codecs, transcoding, recording, conference mix, call arrival rate, network conditions and failover reserve. The configured ceiling is an operator input. Production capacity would additionally need fresh observations, atomic admission and release, and recovery after a node fails.
