import './brand-mark.css'

/** Dialvora logo: full logo per theme, and the symbol alone when the sidebar is collapsed. */
export function BrandMark() {
  return (
    <span className="dialvora-brand" role="img" aria-label="Dialvora">
      <img className="dialvora-full dialvora-full-light" src="/branding/dialvora-logo-light.png?v=6" alt="" aria-hidden="true" />
      <img className="dialvora-full dialvora-full-dark" src="/branding/dialvora-logo-dark.png?v=6" alt="" aria-hidden="true" />
      <img className="dialvora-symbol" src="/branding/dialvora-mark.png" alt="" aria-hidden="true" />
    </span>
  )
}
