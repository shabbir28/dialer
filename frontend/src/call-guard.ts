/**
 * A call lives in this browser tab (the web phone), so reloading the page ends it. While a call is open nothing may reload the
 * page by itself; a reload that was wanted (a deploy replaced the build) waits until the call and its wrap-up are finished.
 */
let active = false
let reloadWanted = false

export const isCallActive = (): boolean => active

/** Called by the web phone: true from dialing or ringing until the call has been saved or discarded. */
export function setCallActive(value: boolean): void {
  active = value
  if (!value && reloadWanted) {
    reloadWanted = false
    window.setTimeout(() => window.location.reload(), 500)
  }
}

/** A reload was wanted while a call is open: remember it and do it afterwards. */
export function deferReload(): void {
  reloadWanted = true
}
