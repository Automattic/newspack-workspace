"use client"

import * as React from "react"
import { cn } from "@/lib/utils"
import { Tabs as TabsPrimitive } from "radix-ui"

function Tabs({
  className,
  orientation = "horizontal",
  ...props
}: React.ComponentProps<typeof TabsPrimitive.Root>) {
  return (
    <TabsPrimitive.Root
      data-slot="tabs"
      data-orientation={orientation}
      orientation={orientation}
      className={cn("group/tabs flex flex-col", className)}
      {...props}
    />
  )
}

function TabsList({
  className,
  ...props
}: React.ComponentProps<typeof TabsPrimitive.List>) {
  return (
    <TabsPrimitive.List
      data-slot="tabs-list"
      className={cn(
        "flex flex-row flex-wrap gap-x-(--tabs-gap) [--tabs-gap:var(--newspack-ui-spacer-5)] shadow-[inset_0_-1px_0_var(--newspack-ui-color-border)]",
        className
      )}
      {...props}
    />
  )
}

function TabsTrigger({
  className,
  ...props
}: React.ComponentProps<typeof TabsPrimitive.Trigger>) {
  return (
    <TabsPrimitive.Trigger
      data-slot="tabs-trigger"
      className={cn(
        "relative inline-flex min-h-(--newspack-ui-spacer-9) flex-none cursor-pointer items-center gap-(--newspack-ui-spacer-1) px-0 font-(family-name:--newspack-ui-font-family-control) text-(length:--newspack-ui-font-size-body) leading-(--newspack-ui-line-height-body) font-(weight:--newspack-ui-font-weight-medium) whitespace-nowrap text-(color:--newspack-ui-color-text-subtle) focus-visible:outline-none",
        "[--tab-indicator:0_0_transparent] [transition:color_var(--newspack-ui-duration-color)_ease,box-shadow_var(--newspack-ui-duration-color)_ease] [box-shadow:var(--tab-indicator)]",
        "hover:text-(color:--newspack-ui-color-text)",
        "data-[state=active]:text-(color:--newspack-ui-color-text) data-[state=active]:[--tab-indicator:inset_0_-2px_0_var(--newspack-ui-color-selected)]",
        "before:absolute before:rounded-(--newspack-ui-radius-tab-inner) before:inset-y-0 before:inset-x-[calc(var(--tabs-gap)/-2)] before:content-[''] before:[transition:box-shadow_var(--newspack-ui-duration-color)_ease]",
        "forced-colors:data-[state=active]:border-b-2 forced-colors:data-[state=active]:border-solid forced-colors:data-[state=active]:border-b-[Highlight]",
        "focus-visible:before:bottom-[2px] focus-visible:before:transition-none focus-visible:before:outline-2 focus-visible:before:-outline-offset-2 focus-visible:before:outline-transparent focus-visible:before:[box-shadow:inset_0_0_0_2px_var(--newspack-ui-color-focus),inset_0_0_0_calc(2px+var(--newspack-ui-focus-halo-width))_var(--newspack-ui-color-focus-halo)]",
        "disabled:pointer-events-none disabled:text-(color:--newspack-ui-color-disabled-ink) [&_svg]:pointer-events-none [&_svg]:shrink-0",
        className
      )}
      {...props}
    />
  )
}

function TabsContent({
  className,
  ...props
}: React.ComponentProps<typeof TabsPrimitive.Content>) {
  return (
    <TabsPrimitive.Content
      data-slot="tabs-content"
      className={cn(
        "my-(--newspack-ui-spacer-6) flex-1 outline-none",
        className
      )}
      {...props}
    />
  )
}

export { Tabs, TabsList, TabsTrigger, TabsContent }
