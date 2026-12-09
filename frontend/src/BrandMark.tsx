/**
 * Dialvora wordmark: a small sound-wave mark in the accent colour followed by the name.
 * Drawn in SVG so it stays sharp at every size and follows light and dark themes.
 */
export function BrandMark() {
  return (
    <span className="brand-mark-wrap">
      <svg className="brand-glyph" viewBox="0 0 32 32" aria-hidden="true">
        <rect width="32" height="32" rx="8" fill="var(--accent)" />
        <path d="M8 13.5v5M12.5 10v12M17 7.5v17M21.5 11v10M26 14v4" stroke="#fff" strokeWidth="2.4" strokeLinecap="round" />
      </svg>
      <span className="brand-name">Dial<span>vora</span></span>
    </span>
  )
}
