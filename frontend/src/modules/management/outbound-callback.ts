/** The call server identifies the requested outbound browser leg as Dialer <destination>. */
export function isOutboundCallback(target: string | null, expires: number, from: string | undefined, name: string | undefined, now: number) {
  return target !== null && now < expires && name === 'Dialer' && from?.replace(/^\+/, '') === target.replace(/^\+/, '')
}
