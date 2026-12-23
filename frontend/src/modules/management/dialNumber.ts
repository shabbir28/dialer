/** A typed or pasted number in any format, as the digits to dial: "(205)947-8503", "205-947-8503", "+1 205 947 8503", "205.947.8503", "tel:+12059478503". */
export const dialable = (text: string): string => {
  const value = text.trim().replace(/^tel:/i, '')
  if (/^ext_/i.test(value)) return value
  const plus = value.startsWith('+') || /^00[1-9]/.test(value) ? '+' : ''
  return plus + value.replace(/^\+|^00(?=[1-9])/, '').replace(/[\s().\-\u2010-\u2015\u00a0]/g, '')
}
