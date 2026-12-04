# Custom Dialer visual system

The reference is Nneka Edeh’s [Bamisoro project](https://dribbble.com/shots/26486735-Bamisoro-AI-Powered-Call-Center-Platform) and the owner-supplied dashboard capture. The public project lists the palette. Its interactive gallery requested human verification in this session. Detailed measurements below come from the supplied image, which includes a browser frame and is scaled. CSS sizes are adaptations for the working application.

## Composition and materials

The reference reads as one continuous dark workspace. The rail and canvas sample at #121212, panel interiors at #111111, subtle edges near #1E1E1E. The selected row samples at #221336 and the purple chart arc at #7C2BCD. Primary controls run through deeper violet. The surrounding purple presentation matte and browser controls belong to the mockup.

The reference rail occupies about 18% of the inner screenshot, with a narrow header, evenly spaced line icons and a separate account area below navigation. Use a 212px desktop rail, a 52px header, 18px primary icons and 16px submenu icons with a 1.8px stroke. Each management destination has its own symbol. Keep a tinted selected row and compact group titles. Small screens use the same icons in the navigation drawer. Accounts with multiple memberships can switch workspaces from their profile.

The dashboard starts with scope and actions, followed by individually outlined KPIs. The next row pairs the daily call trace with agent state distribution. Below it, activity, telephony configuration and service state retain their actual data sources. A quiet neutral ring represents an empty distribution. A missing count displays a dash. Keep the table alternative to the line chart. Never derive a call outcome from the direction of a call.

## Tokens and typography

| Role | Color or measure |
|---|---|
| Published palette | #040207, #1A0561, #008561, #534D4C, #E9E9EB, #9F9EA3, #7B428E |
| Canvas, navigation, panels | #121212, #121212, #141414 |
| Field, hover, panel divider | #111111, #1D1B20, #303033 |
| Text and metadata | #E9E9EB and #9F9EA3 |
| Selected row and action | #221336 and violet #7525BA. Brighter lilac for small link text and focus. |
| Data | Purple, blue and teal distinguish observed series or states. Status also has a text label. |
| Type | Local Inter Variable. Use 400 for body, 500 for controls, 600 for emphasis. Tabular digits share the same family. |
| Scale | 11–12px metadata, 13px controls, 14–16px section titles, 22–26px page headings and metrics. Body line height 1.45–1.5. |
| Spacing | 4px base, 8px control gaps, 12–16px panel gaps, 14–18px panel insets. |
| Shape | 1px low-contrast outlines, 6px controls, 8px panels, restrained shadow on floating surfaces. |

The typeface and icon library of the reference could not be identified. Local Inter supplies the neutral shapes seen in the screenshot. Lucide’s slim, rounded outline at a uniform stroke matches the reference while supplying every required dialer symbol. Tabler and Iconoir offer similar outlines, while Phosphor supports multiple weights. Keeping the installed Lucide family avoids mixed weights and a second icon dependency.

## Components and interaction

Use purple fills for primary actions, dark outlined secondary controls and tinted selection for navigation, tabs and filters. Keep long organization and profile names ellipsized with their full accessible name. Place utility search beside notifications, with a keyboard shortcut on wide screens. Menus and dialogs use a raised surface, divider lines and a visible keyboard focus ring. Hover highlights the destination or chart point. Keyboard chart controls expose the same data. Respect reduced motion.

Tables use a quiet header, thin row separators and tabular values. Row actions stay aligned with their records. Forms retain visible labels, field-level errors and a single primary submit. Loading placeholders use the field and border tones. Empty and unavailable states have explicit text. Login uses the same brand, panel, field and action system with the local lab context visible before authentication. The explicit light preference uses corresponding light surfaces and violet accents.

## Browser comparison

1. The initial reconstruction replaced the compound KPI strip, narrow status column and photo login. Comparison of the signed-in desktop and mobile captures exposed uneven wrapping in the service panel and a repeated headset mark at sign-in. [First pass](.local/phase02/design-pass1/dashboard-1440.png)
2. A single label/value grid aligned the service readings, freshness and badges. The call trace gained a legend, gradient fill, date/value inspection and an accessible table. A lock identifies sign-in, and the existing headset identifies the product. [Laptop review](.local/phase02/design-pass2/dashboard-1366.png)
3. The final pass adjusted audit selection, error and search surfaces, mobile form sizing and drawer targets. The guest chart renders the actual answered and unanswered fixture series. The signed-in chart uses the single seven-day series supplied by its API. The ring uses the organization’s agent states. [Reference alongside final dashboard](.local/phase02/design-final/reference-comparison.png) · [Before and after](.local/phase02/design-final/dashboard-comparison.png) · [Final sign-in](.local/phase02/design-final/login-1440.png)

The active organization, permission-filtered management groups and synthetic-provider labels belong to Custom Dialer. Dashboard health and audit occupy the spaces used for onboarding and commercial activity in the reference. Inter and Lucide ship locally. The frontend-skill informed hierarchy and utility text, design-system guided semantic tokens, UI UX Pro Max guided contrast and responsive review, and ui-styling guided shared controls and the Radix chart switch.
