# VICIdial-style Agent and Non-Agent API

Dialvora offers two plain-text endpoints modelled on VICIdial's `agc/api.php` (Agent API) and `vicidial/non_agent_api.php` (Non-Agent API), so existing CRM and reporting integrations can be pointed at Dialvora with few changes.

| API | URL |
| --- | --- |
| Non-Agent | `/api/v1/vicidial/non-agent` |
| Agent | `/api/v1/vicidial/agent` |

Both accept GET or POST. **Use POST** so the password stays out of access logs.

## Signing in

Parameters: `function`, `user`, `pass`, `source` (1-20 characters, says who is calling). Only `version` needs none of them.

API users are separate from people. A Super Admin or an organization owner creates them (REST: `GET/POST /api/v1/organizations/{id}/api-users`, `PATCH/DELETE .../{credential}`). The password is shown once, on creation or reset. Each API user belongs to one organization, has a level (1-9), named permissions (`api_access`, `view_reports`, `modify_leads`, `modify_users`, `modify_lists`, `modify_campaigns`, `delete_from_dnc`, `agent_api_access`) and an optional IP allow-list. An unknown user and a wrong password give the same reply; after 10 failed attempts in 5 minutes the caller is held for a while.

## Replies

Always HTTP 200 and `text/plain`. Reads print rows (pipe delimited by default; `stage=csv|tab|json`, `header=YES` adds a header row). Writes print `SUCCESS: <function> ... - details`. Failures print `ERROR: <function> <reason> - details`. A refusal never includes a trace.

## Non-Agent functions (level / permission)

| Function | Level, permission | Purpose |
| --- | --- | --- |
| `version` | none | Version line |
| `users_list`, `user_details` | 7, view_reports | People of the organization at or below the API user's level (`user` is the email address) |
| `agent_status`, `logged_in_agents` | 7, view_reports | Live status: READY, PAUSED, INCALL; pause code; calls today |
| `campaigns_list` | 8, view_reports | Campaign code, name, active |
| `list_info` | 8, modify_lists | List name and (`leads_counts=Y`) lead count |
| `lead_search`, `lead_all_info`, `lead_field_info` | 7 | Find leads by phone number or id and read them |
| `add_lead`, `update_lead` | 8, modify_leads | Add, change or delete (`delete_lead=Y`) a lead. Duplicates in a list are refused (`duplicate_check=DUPSYS` also refuses system-wide). A suppressed or Do Not Call number is **always** refused |
| `add_dnc_phone`, `delete_dnc_phone` | 8, modify_lists (delete also delete_from_dnc) | `campaign_id=SYSTEM_INTERNAL` or a campaign code |
| `check_phone_number` | 8 | `PHONE: <digits>\|1\|` dialable, `\|0\|DNC` or `\|0\|SUPPRESSED` blocked |
| `phone_number_log` | 7, view_reports | Softphone calls to or from a number |

## Agent functions

`agent_user` is the agent's email address or user id; the agent must be signed in.

| Function | Parameters | Effect |
| --- | --- | --- |
| `version` | | Version line |
| `external_pause` | `value=PAUSE\|RESUME` | Pauses or resumes the agent (same rules as the softphone) |
| `pause_code` | `value` (max 6) | Sets the pause code of a paused agent (must be one of the campaign's codes) |
| `logout` | `value=LOGOUT` | Ends the agent's sessions at once; the agent sees a notice on the sign-in page |
| `calls_in_queue_count` | `value=DISPLAY` | Inbound calls waiting in queues |

## Not offered yet

Functions that drive a live call (`external_dial`, `external_hangup`, `transfer_conference`, `recording`, `park_call`, ...) are not part of this release: the softphone keeps its call state in the browser, so an outside request cannot move a call safely, and development here never originates live calls. They answer `ERROR: <function> NOT VALID`. The same applies to the Non-Agent write functions for users, campaigns, lists, phones and DIDs, and to lead status (`status`, callbacks, hopper), which Dialvora keeps elsewhere. Unknown parameters are ignored.

## Example

```
curl -s -X POST https://dialvora.goconnectivo.com/api/v1/vicidial/non-agent \
  -d function=add_lead -d user=crm -d pass=... -d source=crm \
  -d phone_number=2125550143 -d list_id=12 -d first_name=Ada
SUCCESS: add_lead LEAD HAS BEEN ADDED - 12125550143|crm|12|4711|0
```
