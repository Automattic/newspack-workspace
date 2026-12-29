"use client"

import * as React from "react"
import { cn } from "@/lib/utils"
import { Switch as SwitchPrimitive } from "radix-ui"

import { Label } from "@/components/ui/label"

type SwitchIcons =
  | { iconOff: React.ReactNode; iconOn: React.ReactNode }
  | { iconOff?: never; iconOn?: never }

type SwitchProps = Omit<
  React.ComponentProps<typeof SwitchPrimitive.Root>,
  "children" | "asChild"
> &
  SwitchIcons & {
    label: string
    hideLabel?: boolean
  }

const icon =
  "absolute inset-0 grid place-content-center transition-[opacity,rotate] duration-(--newspack-ui-duration-indicator) ease-(--newspack-ui-ease-out) motion-reduce:transition-none rtl:-scale-x-100 [&>svg]:size-(--newspack-ui-spacer-3) [&>svg:not([fill])]:fill-current"

function Switch({
  className,
  id,
  label,
  hideLabel = false,
  iconOff,
  iconOn,
  ...props
}: SwitchProps) {
  const generatedId = React.useId()
  const switchId = id ?? generatedId
  const hasIcons = Boolean(iconOff && iconOn)

  return (
    <div
      data-slot="switch-field"
      className="relative inline-flex min-h-(--newspack-ui-target-size) items-center gap-(--newspack-ui-spacer-1)"
    >
      <Label
        htmlFor={switchId}
        className={cn(
          "cursor-pointer font-(weight:--newspack-ui-font-weight-regular) has-[~[data-disabled]]:cursor-not-allowed has-[~[data-disabled]]:text-(color:--newspack-ui-color-text-subtle)",
          hideLabel && "sr-only"
        )}
      >
        {label}
      </Label>
      <SwitchPrimitive.Root
        id={switchId}
        data-slot="switch"
        className={cn(
          "group/switch relative shrink-0 cursor-pointer rounded-full border border-(color:--newspack-ui-color-input-border) bg-transparent outline-offset-2 rtl:-scale-x-100",
          "before:absolute before:top-1/2 before:right-0 before:h-(--newspack-ui-target-size) before:-translate-y-1/2",
          hideLabel ? "before:left-0" : "before:-left-(--newspack-ui-spacer-1)",
          hasIcons
            ? "h-[calc(var(--newspack-ui-spacer-6)-var(--newspack-ui-spacer-half))] w-(--newspack-ui-spacer-9)"
            : "h-(--newspack-ui-spacer-5) w-(--newspack-ui-spacer-8)",
          "transition-[background-color,border-color] duration-(--newspack-ui-duration-indicator) ease-(--newspack-ui-ease-out) motion-reduce:transition-none",
          "focus-visible:outline-2 focus-visible:outline-solid focus-visible:outline-(--newspack-ui-color-focus)",
          "hover:data-[state=unchecked]:not-disabled:border-(color:--newspack-ui-color-text)",
          "data-[state=checked]:border-(color:--newspack-ui-color-mark) data-[state=checked]:bg-(--newspack-ui-color-mark)",
          "disabled:cursor-not-allowed disabled:border-(color:--newspack-ui-color-border) disabled:data-[state=unchecked]:border-dashed",
          "disabled:data-[state=checked]:border-(color:--newspack-ui-color-text-subtle) disabled:data-[state=checked]:bg-(--newspack-ui-color-text-subtle)",
          "forced-color-adjust-none forced-colors:border-[ButtonText] forced-colors:hover:data-[state=unchecked]:not-disabled:border-[ButtonText] forced-colors:focus-visible:outline-[CanvasText] forced-colors:data-[state=checked]:border-[Highlight] forced-colors:data-[state=checked]:bg-[Highlight] forced-colors:disabled:border-[GrayText] forced-colors:disabled:data-[state=checked]:border-[GrayText] forced-colors:disabled:data-[state=checked]:bg-[GrayText]",
          className
        )}
        {...props}
      >
        {!hasIcons && (
          <>
            <span
              aria-hidden="true"
              className="absolute top-1/2 right-[6px] size-2 -translate-y-1/2 rounded-full border-[1.5px] border-(color:--newspack-ui-color-text-muted) group-data-[state=checked]/switch:hidden group-disabled/switch:border-(color:--newspack-ui-color-text-subtle) forced-colors:border-[ButtonText] forced-colors:group-disabled/switch:border-[GrayText]"
            />
            <span
              aria-hidden="true"
              className="absolute top-1/2 left-[9.25px] hidden h-[9px] w-[1.5px] -translate-y-1/2 bg-(--newspack-ui-color-surface) group-data-[state=checked]/switch:block forced-colors:bg-[Canvas]"
            />
          </>
        )}
        <SwitchPrimitive.Thumb
          data-slot="switch-thumb"
          className={cn(
            "absolute left-0.5 block rounded-full bg-(--newspack-ui-color-text-muted) transition-[translate,background-color] duration-(--newspack-ui-duration-indicator) ease-(--newspack-ui-ease-out) motion-reduce:transition-none",
            hasIcons
              ? "top-0.5 size-[22px] data-[state=checked]:translate-x-5"
              : "top-0.5 size-[18px] data-[state=checked]:translate-x-4",
            "data-[state=checked]:bg-(--newspack-ui-color-surface) data-[disabled]:data-[state=unchecked]:bg-(--newspack-ui-color-text-subtle)",
            "forced-colors:bg-[ButtonText] forced-colors:data-[state=checked]:bg-[Canvas] forced-colors:data-[disabled]:data-[state=unchecked]:bg-[GrayText]"
          )}
        >
          {hasIcons && (
            <span aria-hidden="true">
              <span
                className={cn(
                  icon,
                  "text-(color:--newspack-ui-color-surface) group-data-[state=checked]/switch:rotate-90 group-data-[state=checked]/switch:opacity-0 forced-colors:text-[Canvas]"
                )}
              >
                {iconOff}
              </span>
              <span
                className={cn(
                  icon,
                  "-rotate-60 text-(color:--newspack-ui-color-mark) opacity-0 group-data-[state=checked]/switch:rotate-0 group-data-[state=checked]/switch:opacity-100 group-disabled/switch:text-(color:--newspack-ui-color-text-subtle) forced-colors:text-[CanvasText] forced-colors:group-disabled/switch:text-[GrayText]"
                )}
              >
                {iconOn}
              </span>
            </span>
          )}
        </SwitchPrimitive.Thumb>
      </SwitchPrimitive.Root>
    </div>
  )
}

export { Switch }
