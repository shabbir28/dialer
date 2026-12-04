# Historical report metrics

M17 reads PostgreSQL projections owned by the selected organization. Dates use the requested IANA timezone. A day runs from local midnight up to the next local midnight, including daylight-saving transitions. The API permits one to 31 calendar days and sorts by day ascending. A returned zero means the period was queried; a missing denominator gives a null percentage.

| Metric | Definition | Source |
|---|---|---|
| Observed calls | Number of distinct stored call projections grouped by the date of their latest observation | M09 `call_records.last_event_at`; one projection per tenant and correlation ID |
| Completed calls | Observed call projections with the current state `completed` | M09 lifecycle projection |
| Incomplete calls | Observed call projections with current state `incomplete`. Active calls contribute only to the overall count. | M09 lifecycle projection |
| Completion rate | Completed calls divided by observed calls for the same day, times 100, rounded to two decimal places | M09 projection |
| Dispositions | Recorded outcomes grouped by their server receipt date. A retry of the same categorization is deduplicated. | M14 disposition register |
| QA revisions | Number of evaluation revisions entered by authorized reviewers that day | M15 evaluation history |

The operational dashboard separately groups the start of a call in UTC. The historical report attributes a projection to its last observation. Later synthetic events can change a historical query; an export contains the aggregate snapshot computed by its job. CSV exports contain only dates, counts and percentages. Each expires one hour after request. Job execution rechecks the actor and membership, and the download checks ownership and permission again. Use `php artisan reports:dispatch-pending` to redeliver pending jobs after a queue outage. File cache and synchronous queue are the development fallbacks; Redis worker acceptance remains open.
## Reference dashboard and reports

Dashboard call totals count a local call once when its direction is inbound or outbound and its start time is observed by the dashboard timestamp. Day and month boundaries use the organization's configured time zone. The latest ten use descending start time and ID. Average talk time includes single-leg calls started today with a valid observed answer and end. Missing native channel telemetry is displayed as unavailable.

Agent time uses successive state observations from the same agent. A closed interval contributes seconds to wait, talk, pause or wrap-up according to its opening state. The query splits intervals at midnight in the selected time zone, including daylight-saving transitions. Open and offline intervals contribute no duration. Observed time is the denominator for the state percentages. First and last observations indicate the measured bounds of the day. They are independent of payroll attendance.

The 14 sample reports read explicitly selected synthetic observations. A successful transfer share uses all transfer attempts. SIP answer rate uses all carrier attempts. Sample average call duration uses answered attempts. Agent schedule adherence divides attended minutes by scheduled minutes. Zero observations produce an empty table. [Per-report coverage](MORPHEUS_HISTORICAL_REPORTS.md)

## Historical workspace reports

| Report | Date attribution and measure |
| --- | --- |
| Call History, Inbound Calls | Use the observed call start, with the latest observation as a fallback when no start is present. Answer time uses the earliest eligible observed leg answer. Calls with gaps do not contribute measured answer or duration values. |
| Inbound SLA | Use calls with an observed start and queue. Offered calls form the denominator. Count an answer within the selected number of seconds from first observed call start. Calls with gaps cannot count as answered within target. Native queue entry is unavailable. |
| Disposition Summary, Disposition Report | Use the outcome receipt time. Share uses the disposition count after date and category filters. |
| Callbacks | Use the scheduled callback time. A recorded cancellation distinguishes cancelled requests from pending requests. |
| Call Recordings | Use observed call time with a latest-observation fallback. Queries include metadata within its retention period. Playback requires its separate access grant. |
| Admin Activity | Use the workspace audit event receipt time. |
| Billing & Usage | Use reconciliation receipt time. Keep currencies separate in each group and store amounts in the currency’s minor units. |
