/** Same normalization as the server: digits only, and a ten-digit national number gets the leading 1. */
const normalize = (value: string) => {
  const digits = value.replace(/\D+/g, '')
  return digits.length === 10 ? '1' + digits : digits
}

/** The call server identifies the requested outbound browser leg as Dialer <destination>. */
export function isOutboundCallback(target: string | null, expires: number, from: string | undefined, name: string | undefined, now: number) {
  return target !== null && now < expires && name === 'Dialer' && from !== undefined && normalize(from) === normalize(target)
}
