import './brand-mark.css'

/** Compact DV monogram with a theme-aware Dial Vora wordmark. */
export function BrandMark() {
  return (
    <span className="dialvora-brand" role="img" aria-label="Dial Vora">
      <img className="dialvora-symbol" src="/branding/dv-original.png" alt="" aria-hidden="true" />
      <span className="dialvora-wordmark" aria-hidden="true">Dial <span>Vora</span></span>
    </span>
  )
}