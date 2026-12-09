import { useEffect, useRef } from 'react'

/**
 * A slowly rotating 3D torus rendered as ASCII characters on a canvas, used behind the sign-in card.
 * Pure canvas (no WebGL dependency). The pointer tilts the shape a little; the animation pauses while
 * the tab is hidden and draws a single still frame when the user prefers reduced motion.
 */
const RAMP = ' .-:-=+'

export function AsciiBackdrop() {
  const ref = useRef<HTMLCanvasElement>(null)

  useEffect(() => {
    const canvas = ref.current
    if (!canvas) return
    const ctx = canvas.getContext('2d')
    if (!ctx) return
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches
    const cellW = 8, cellH = 14
    let cols = 0, rows = 0, frame = 0, raf = 0, last = 0
    let tiltX = 0, tiltY = 0, aimX = 0, aimY = 0
    let colour = '#8a8a8a'

    const readColour = () => {
      colour = getComputedStyle(document.documentElement).getPropertyValue('--ascii').trim() || '#8a8a8a'
    }
    const resize = () => {
      const dpr = Math.min(window.devicePixelRatio || 1, 2)
      const w = canvas.clientWidth, h = canvas.clientHeight
      canvas.width = Math.round(w * dpr)
      canvas.height = Math.round(h * dpr)
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0)
      cols = Math.ceil(w / cellW)
      rows = Math.ceil(h / cellH)
    }

    const draw = (t: number) => {
      const A = t * 0.00042 + tiltY, B = t * 0.00027 + tiltX
      const cA = Math.cos(A), sA = Math.sin(A), cB = Math.cos(B), sB = Math.sin(B)
      const size = cols * rows
      const zbuf = new Float32Array(size)
      const lum = new Int8Array(size).fill(-1)
      // Scale the torus to the viewport: wide enough that it shows on both sides of the card.
      const scaleX = Math.min(cols * 0.3, rows * 0.62 * (cellH / cellW) * 0.5)
      const scaleY = scaleX * (cellW / cellH)
      const cx = cols / 2, cy = rows / 2
      const R1 = 1, R2 = 2.1, K2 = 6
      for (let theta = 0; theta < 6.283; theta += 0.07) {
        const ct = Math.cos(theta), st = Math.sin(theta)
        for (let phi = 0; phi < 6.283; phi += 0.022) {
          const cp = Math.cos(phi), sp = Math.sin(phi)
          const circleX = R2 + R1 * ct, circleY = R1 * st
          const x = circleX * (cB * cp + sA * sB * sp) - circleY * cA * sB
          const y = circleX * (sB * cp - sA * cB * sp) + circleY * cA * cB
          const z = K2 + cA * circleX * sp + circleY * sA
          const ooz = 1 / z
          const xp = Math.floor(cx + scaleX * ooz * x * 1.9)
          const yp = Math.floor(cy - scaleY * ooz * y * 1.9)
          if (xp < 0 || xp >= cols || yp < 0 || yp >= rows) continue
          const L = cp * ct * sB - cA * ct * sp - sA * st + cB * (cA * st - ct * sA * sp)
          const i = xp + yp * cols
          if (ooz > zbuf[i]!) {
            zbuf[i] = ooz
            lum[i] = L > 0 ? Math.min(RAMP.length - 1, 1 + Math.floor(L * 4.2)) : (L > -0.5 ? 1 : 0)
          }
        }
      }
      ctx.clearRect(0, 0, canvas.width, canvas.height)
      ctx.fillStyle = colour
      ctx.font = '12px "Cascadia Code", Consolas, ui-monospace, monospace'
      ctx.textBaseline = 'top'
      for (let y = 0; y < rows; y++) {
        for (let x = 0; x < cols; x++) {
          const l = lum[x + y * cols]!
          if (l > 0) ctx.fillText(RAMP[l]!, x * cellW, y * cellH)
        }
      }
    }

    const loop = (now: number) => {
      raf = requestAnimationFrame(loop)
      if (now - last < 33) return // about 30 frames a second is plenty for this effect
      last = now
      tiltX += (aimX - tiltX) * 0.04
      tiltY += (aimY - tiltY) * 0.04
      frame += 33
      draw(frame)
    }
    const onPointer = (e: PointerEvent) => {
      aimX = (e.clientX / window.innerWidth - 0.5) * 0.9
      aimY = (e.clientY / window.innerHeight - 0.5) * 0.9
    }
    const onVisibility = () => {
      cancelAnimationFrame(raf)
      if (!document.hidden && !reduce) raf = requestAnimationFrame(loop)
    }

    readColour()
    resize()
    draw(9000)
    const themeWatch = new MutationObserver(() => { readColour(); if (reduce) draw(9000) })
    themeWatch.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] })
    const onResize = () => { resize(); if (reduce) draw(9000) }
    window.addEventListener('resize', onResize)
    document.addEventListener('visibilitychange', onVisibility)
    if (!reduce) {
      window.addEventListener('pointermove', onPointer)
      raf = requestAnimationFrame(loop)
    }
    return () => {
      cancelAnimationFrame(raf)
      themeWatch.disconnect()
      window.removeEventListener('resize', onResize)
      window.removeEventListener('pointermove', onPointer)
      document.removeEventListener('visibilitychange', onVisibility)
    }
  }, [])

  return <canvas ref={ref} className="ascii-backdrop" aria-hidden="true" />
}
