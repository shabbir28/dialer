import * as TogglePrimitive from '@radix-ui/react-toggle-group'
import type { ComponentProps } from 'react'

export function ToggleGroup(props: ComponentProps<typeof TogglePrimitive.Root>) {
  return (
    <TogglePrimitive.Root
      {...props}
      data-slot="toggle-group"
      className="chart-switch inline-flex shrink-0 items-center"
    />
  )
}

export function ToggleGroupItem(props: ComponentProps<typeof TogglePrimitive.Item>) {
  return (
    <TogglePrimitive.Item
      {...props}
      data-slot="toggle-group-item"
      className="min-w-0 whitespace-nowrap px-2.5 py-1 text-xs font-medium"
    />
  )
}
