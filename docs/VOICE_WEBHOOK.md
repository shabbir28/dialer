# Programmable voice (webhook) for inbound numbers

A number whose route is **Programmable voice (webhook)** hands every inbound call to your own endpoint. The dialer asks
the endpoint what to do and carries the answer out on the call.

## How a call runs

1. The carrier delivers the call to Asterisk. The generated dialplan (`did_routes.conf`) hands it to the loopback service
   `custom-dialer-voice` (`php artisan dialer:serve-voice`, AGI on `127.0.0.1:4574`).
2. The service looks the number up (approved, active, webhook route), requests the **Voice URL** and reads the XML.
3. Each instruction runs in order. `Gather` and `Redirect` fetch the next document and carry on with that.
4. If the Voice URL errors, times out, returns something that is not valid XML or is too large, the **Fallback URL** is tried.
   With no working address the call is hung up without being answered.

The dialplan changes when a number is approved, switched on or off, or its route is edited. Nothing is edited by hand.

## The request

`POST` (form body) or `GET` (query string) with: `CallSid`, `From`, `To`, `Direction` (`inbound`), `CallStatus`
(`ringing`, then `in-progress` after a Gather), `Digits` (after a Gather) and `Fallback=1` (on the fallback address).

When a signing secret is set the request carries `X-Dialer-Timestamp` and
`X-Dialer-Signature` = hex `HMAC-SHA256(secret, timestamp + "." + payload)`, where the payload is the raw form body of a
POST or the full request address of a GET. Reject requests whose timestamp is old.

## The reply

`Content-Type` must be XML, status 2xx, at most 64 KB, at most 50 instructions:

```xml
<Response>
  <Play>hello-world</Play>
  <Gather action="/menu" numDigits="1" timeout="8" finishOnKey="#">
    <Play>press-1</Play>
  </Gather>
  <Dial timeout="25"><Number>1001</Number></Dial>
  <Hangup/>
</Response>
```

| Instruction | What it does |
|---|---|
| `Play` | Plays a sound that exists on the call server, by name without extension (`hello-world`). `digits="123"` speaks digits. |
| `Say` | Speaks `as="digits"`, `as="number"` or `as="alpha"` content. **Free text is skipped**: no speech engine is installed. |
| `Pause length="n"` | Waits 1–30 seconds. |
| `Gather` | Plays its `Play`/`Say` prompts (a key press interrupts them), collects up to `numDigits` (1–20, default 1) keys, waiting `timeout` seconds (1–30, default 5) for each and stopping at `finishOnKey` (default `#`, empty for none). With digits, sends them to `action` (default: the Voice URL) using `method` and carries on with that document. With no digits it moves to the next instruction. |
| `Dial` | Rings your workspace's extensions (`<Number>1001</Number>`, up to five, all at once) for `timeout` seconds (5–60, default 30). If answered, the call ends when it ends; otherwise the next instruction runs. Outside numbers are refused. |
| `Enqueue` | Puts the caller in the workspace queue (`support`) until a free softphone agent answers. |
| `Redirect` | Fetches another document (`method` GET or POST). Relative addresses stay on your host. |
| `Hangup` | Ends the call. |
| `Reject reason="busy\|rejected"` | Refuses the call without answering. |

## Built-in demo endpoint

`GET` or `POST` `https://<your dialer domain>/api/v1/voice/demo` is a public, ready-made voice endpoint (60 requests a
minute). It greets the caller and offers a menu: **1** goes to the workspace queue, **2** reads the caller's number back,
any other key repeats the menu. In the number editor, choose Programmable voice and press "Use the built-in demo endpoint"
to fill it in (method GET), then approve the number.

## Limits and safety

- Only public `https://` addresses are used; the host name is resolved by the dialer and the connection is pinned to a
  public address. Redirects are not followed. Private, loopback and reserved addresses are refused.
- At most 12 documents are fetched per call. An unknown instruction refuses the whole document.
- A document can reach only its own workspace's extensions and queue, never an outside number.
- The signing secret is stored encrypted and is never shown again.
- Recording is off for these calls. Say text and recorded voicemail are not available yet.

## Operating it

`infrastructure/asterisk/apply-call-controls.sh` installs the `custom-dialer-voice` unit and sets `DIALER_VOICE_LANGUAGE`
to the installed sound folder (for example `en_US_f_Allison`), without which sounds such as `hello-world` are not found. Check with
`systemctl status custom-dialer-voice`; failures are logged as `voice.*` events without addresses or caller data.
