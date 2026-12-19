"use client"

/* Animated drop-in for `@ui-sdk/react/input`: same parts, same props. Swap the import and keep your code.
   This file adds motion only. Colours, radii, shadows and spacing stay yours. */

import {
  Input as InputPart,
  InputClear as InputClearPart,
  InputGroup as InputGroupPart,
} from "@ui-sdk/react/input"
import { FieldDescription, FieldError } from "@ui-sdk/react/field"
import { createParts } from "@ui-sdk/react/primitive"
import * as React from "react"

import { inputMessage, type InputMessageLayer, type InputMessageWord } from "@/components/ui-hanami/core/input-core"
import { cn } from "@/lib/utils"

/* UI SDK accepts a class name or a function of state; keep both working. */
function withClass<S>(base: string, className: string | ((state: S) => string | undefined) | undefined) {
  return typeof className === "function" ? (state: S) => cn(base, className(state)) : cn(base, className)
}

export * from "@ui-sdk/react/input"

/* The focus ring is the outline. It starts 10px out and 0px wide and closes in onto the field
   on a spring, easing from its resting colour to its focus colour as it lands, while the hairline
   (a box-shadow) changes colour on a short clock of its own. On blur it lets go fast. Give the
   outline a strong colour at rest and a soft one on focus: `outline-ring focus-visible:outline-[3px] focus-visible:outline-ring/30`.
   The 10px close-in and the long spring scale with --kf-flourish; at 0 the ring simply fades on. */
const ringMotion =
  "outline-offset-[calc(10px*var(--kf-flourish,1))] " +
  "[transition:outline-offset_calc(160ms*var(--kf-speed,1))_var(--ease-house),outline-width_calc(160ms*var(--kf-speed,1))_var(--ease-house),outline-color_0s_linear_calc(160ms*var(--kf-speed,1)),box-shadow_calc(150ms*var(--kf-speed,1))_var(--ease-house),background-color_calc(150ms*var(--kf-speed,1))_var(--ease-house)] " +
  "motion-reduce:[transition:none]!"

function Input({ className, ...props }: React.ComponentProps<typeof InputPart>) {
  return (
    <InputPart className={withClass(
      cn(
        ringMotion, "focus-visible:outline-offset-0 focus-visible:[transition:outline-offset_calc((150ms+750ms*var(--kf-flourish,1))*var(--kf-speed,1))_var(--ease-spring),outline-width_calc((150ms+750ms*var(--kf-flourish,1))*var(--kf-speed,1))_var(--ease-spring),outline-color_calc((150ms+550ms*var(--kf-flourish,1))*var(--kf-speed,1))_var(--ease-house),box-shadow_calc(150ms*var(--kf-speed,1))_var(--ease-house),background-color_calc(150ms*var(--kf-speed,1))_var(--ease-house)]",
      ),
      className,
    )} {...props} />
  )
}

/* In a group the ring belongs to the group and follows the input's focus. */
function InputGroup({ className, ...props }: React.ComponentProps<typeof InputGroupPart>) {
  return (
    <InputGroupPart
      className={withClass(
        cn(
          ringMotion, "has-[input:focus-visible]:outline-offset-0 has-[input:focus-visible]:[transition:outline-offset_calc((150ms+750ms*var(--kf-flourish,1))*var(--kf-speed,1))_var(--ease-spring),outline-width_calc((150ms+750ms*var(--kf-flourish,1))*var(--kf-speed,1))_var(--ease-spring),outline-color_calc((150ms+550ms*var(--kf-flourish,1))*var(--kf-speed,1))_var(--ease-house),box-shadow_calc(150ms*var(--kf-speed,1))_var(--ease-house),background-color_calc(150ms*var(--kf-speed,1))_var(--ease-house)]",
        ),
        className,
      )}
      {...props}
    />
  )
}

/* Only in the page while there is text to clear: it pops in, and presses with a pop release.
   The pop (scale, turn) and the press scale with --kf-flourish; at 0 it fades in. */
function InputClear({ className, ...props }: React.ComponentProps<typeof InputClearPart>) {
  return (
    <InputClearPart
      className={withClass(
        cn(
          "[transition:scale_calc(300ms*var(--kf-speed,1))_var(--ease-pop),opacity_calc(200ms*var(--kf-speed,1))_var(--ease-house),rotate_calc(300ms*var(--kf-speed,1))_var(--ease-pop),color_calc(150ms*var(--kf-speed,1)),background-color_calc(150ms*var(--kf-speed,1))]",
          "starting:scale-[calc(1-0.5*var(--kf-flourish,1))] starting:rotate-[calc(-45deg*var(--kf-flourish,1))] starting:opacity-0 active:scale-[calc(1-0.15*var(--kf-flourish,1))]",
          "motion-reduce:[transition:none]!",
        ),
        className,
      )}
      {...props}
    />
  )
}

/* The message under a field (`@/components/core/input`): it opens and closes its own height on a
   spring, and when its text changes only the words and digits that changed move. New words rise in
   out of a blur, gone ones rise out; a digit that changed rolls (down for a number that went down),
   and a new column opens its width. Feedback (runs at any --kf-flourish): the height, the fades and
   the column width. Flourish (scaled by --kf-flourish, gone at 0): the rise, the roll and the blur.
   Reduced motion: the row jumps open and shut, words and digits only fade.
   It sits in a Field's gap: the row brings its own space above (--im-gap, default the Field's gap),
   so a closed message takes none. */
const t = (ms: number) => `calc(${ms}ms*var(--kf-speed,1))`
const fl = (value: string) => `calc(${value}*var(--kf-flourish,1))`
const S = "[data-slot=input-message]"

const messageCss = `
${S}{min-width:0;margin-top:calc(-1*var(--im-gap,var(--field-gap,0.375rem)))}
${S} [data-slot=input-message-row]{display:grid;grid-template-rows:1fr;transition:grid-template-rows ${t(530)} var(--ease-spring),opacity ${t(150)} var(--ease-house)}
${S} [data-slot=input-message-row][data-closed]{grid-template-rows:0fr;opacity:0}
${S} [data-im=box]{min-height:0;overflow:hidden}
${S} [data-slot=input-message-frame]{height:var(--im-height,auto);transition:height ${t(530)} var(--ease-spring)}
${S} [data-im=copy]{padding-top:var(--im-gap,var(--field-gap,0.375rem));transition:translate ${t(200)} var(--ease-house),filter ${t(200)} var(--ease-house)}
${S} [data-im=layers]{position:relative}
${S} [data-im=layer][data-leaving]{position:absolute;inset:0;pointer-events:none}
${S} [data-im=word]{display:inline-block;white-space:pre}
${S} [data-im=word][data-phase=enter]{transition:opacity ${t(200)} var(--ease-house),translate ${t(200)} var(--ease-house),filter ${t(200)} var(--ease-house)}
${S} [data-im=word][data-phase=leave]{opacity:0;translate:0 ${fl("-0.3em")};filter:blur(${fl("2px")});transition:opacity ${t(150)} var(--ease-house),translate ${t(150)} var(--ease-house),filter ${t(150)} var(--ease-house)}
${S} [data-phase=hidden]{visibility:hidden}
${S} [data-im=number]{--im-roll:${fl("0.6em")};display:inline-block;direction:ltr;font-variant-numeric:tabular-nums}
${S} [data-im=number][data-direction=down]{--im-roll:${fl("-0.6em")}}
${S} [data-im=column]{display:inline-grid;grid-template-columns:1fr;justify-items:center;transition:grid-template-columns ${t(530)} var(--ease-spring),opacity ${t(150)} var(--ease-house)}
${S} [data-im=column][data-phase=close]{grid-template-columns:0fr;opacity:0}
${S} [data-im=digit]{min-width:0;transition:translate ${t(350)} var(--ease-spring),opacity ${t(150)} var(--ease-house),filter ${t(150)} var(--ease-house)}
${S} [data-im=digit][data-phase=leave]{opacity:0;translate:0 calc(-1*var(--im-roll));filter:blur(${fl("2px")})}
@starting-style{
${S} [data-slot=input-message-row][data-entering]{grid-template-rows:0fr;opacity:0}
${S} [data-entering] [data-im=copy]{translate:0 ${fl("0.3em")};filter:blur(${fl("4px")})}
${S} [data-im=word][data-phase=enter]{opacity:0;translate:0 ${fl("0.3em")};filter:blur(${fl("4px")})}
${S} [data-im=column][data-added][data-phase=enter]{grid-template-columns:0fr;opacity:0}
${S} [data-im=column][data-phase=close]{grid-template-columns:1fr;opacity:1}
${S} [data-im=digit][data-phase=enter]{opacity:0;translate:0 var(--im-roll);filter:blur(${fl("2px")})}
}
@media (prefers-reduced-motion:reduce){
${S} :is([data-slot=input-message-row],[data-slot=input-message-frame],[data-im=column]){transition:none}
${S} :is([data-im=copy],[data-im=word],[data-im=digit]){translate:none!important;filter:none!important}
}
[data-im=reader]{position:absolute;width:1px;height:1px;margin:0;overflow:hidden;clip-path:inset(50%);white-space:nowrap}
`

const MessageParts = createParts(inputMessage, { root: "div", row: "div", frame: "div" })

function MessageNumber({ word, direction }: { word: InputMessageWord; direction: InputMessageLayer["direction"] }) {
  return (
    <span data-im="number" data-direction={direction}>
      {word.digits?.map(({ key, text, phase, added }) => (
        <span key={key} data-im="column" data-phase={phase} data-added={added ? "" : undefined}>
          <span data-im="digit" data-phase={phase}>
            {text}
          </span>
        </span>
      ))}
    </span>
  )
}

type InputMessageProps = {
  /** The message. Empty or undefined closes the row. */
  text?: string
  /** "description" is help text; "error" marks the Field invalid's message and is announced once per text. Default: "description". */
  tone?: "description" | "error"
  className?: string
  style?: React.CSSProperties
}

/* Use it inside a Field, under the control. The drawing is hidden from screen readers; beside it a
   visually hidden FieldDescription or FieldError carries the same text, so the control is described
   by it and a new error is announced once. */
function InputMessage({ text, tone = "description", className, style }: InputMessageProps) {
  return (
    <>
      <style href="kf-input-message" precedence="default">
        {messageCss}
      </style>
      {text && tone === "description" && <FieldDescription data-im="reader">{text}</FieldDescription>}
      {text && tone === "error" && (
        <FieldError key={text} match role="alert" data-im="reader">
          {text}
        </FieldError>
      )}
      <MessageParts.Root text={text} data-tone={tone} className={className} style={style}>
        {({ layers }) => (
          <MessageParts.Row>
            <div data-im="box">
              <MessageParts.Frame>
                <div data-im="copy">
                  <div data-im="layers">
                    {layers.map(({ id, leaving, direction, words }) => (
                      <div key={id} data-im="layer" data-leaving={leaving ? "" : undefined}>
                        {words.map((word, i) => (
                          <span key={word.key} data-im="word" data-phase={word.phase}>
                            {word.digits ? <MessageNumber word={word} direction={direction} /> : word.text}
                            {i < words.length - 1 && " "}
                          </span>
                        ))}
                      </div>
                    ))}
                  </div>
                </div>
              </MessageParts.Frame>
            </div>
          </MessageParts.Row>
        )}
      </MessageParts.Root>
    </>
  )
}

export { Input, InputClear, InputGroup, InputMessage, type InputMessageProps }
