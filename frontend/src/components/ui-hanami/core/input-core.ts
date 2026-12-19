/* An input's message, as a UI SDK primitive: the help or error line under a field, drawn so that it
   opens and closes its own height and, when the text changes, only the words and digits that changed
   move. UI SDK's FieldDescription and FieldError swap their text at once; this keeps the text it is
   leaving for as long as that takes to animate.

   Each text is a layer. When the text changes, the old layer stays on top with its words where they
   were: words that are gone rise out, words that stay are hidden there (the new layer shows them in
   the same place), and in a number only the digits that changed roll. Digits are matched by column
   from the right, so 9 → 10 keeps the units column and opens a new tens column. A number that went
   down rolls the other way. Once every animation settles, only the newest layer is kept.

   It is only the drawing: the text a screen reader hears and an agent reads is in the Field's own
   description or error, which the styled InputMessage renders beside it. */

import { definePrimitive, openAttrs } from "@ui-sdk/core"

type Phase = "still" | "enter" | "leave" | "hidden" | "close"
type Digit = { key: string; text: string; phase: Phase; added?: boolean }
type Word = { key: string; text: string; phase: Phase; digits?: Digit[] }
type Layer = { id: number; leaving: boolean; direction: "up" | "down"; words: Word[] }

type InputMessageOptions = { text?: string }
type InputMessageState = { wanted: string; text: string; open: boolean; present: boolean; entering: boolean; layers: Layer[] }

const LAYERS = 3
const NUMBER = /^\d+(?:[.,:/]\d+)*%?$/

const amount = (word: string) => Number.parseFloat(word.replaceAll(",", ""))

const toColumns = (word: string): Digit[] => Array.from(word, (text, i) => ({ key: String(word.length - i), text, phase: "still" }))

const toWords = (text: string): Word[] =>
  text.split(" ").map((word, i) =>
    NUMBER.test(word) ? { key: `${i}:#`, text: word, phase: "still", digits: toColumns(word) } : { key: `${i}:${word}`, text: word, phase: "still" },
  )

const find = <T extends { key: string }>(list: T[] | undefined, key: string) => list?.find((item) => item.key === key)
const alive = (digits: Digit[] = []) => digits.filter((digit) => digit.phase !== "close")

const nextDigits = (before: Digit[], now: Digit[]): Digit[] => [
  ...before.filter(({ key }) => !find(now, key)).map((digit): Digit => ({ ...digit, phase: "close" })),
  ...now.map((digit): Digit => {
    const previous = find(before, digit.key)
    return { ...digit, phase: previous?.text === digit.text ? "still" : "enter", added: !previous }
  }),
]

const change = (layers: Layer[], text: string): Layer[] => {
  const before = layers[layers.length - 1]
  const words = toWords(text)
  let direction: Layer["direction"] = "up"

  const incoming = words.map((word): Word => {
    const previous = find(before.words, word.key)
    if (!previous) return { ...word, phase: "enter" }
    if (!word.digits) return word
    if (amount(word.text) < amount(previous.text)) direction = "down"
    return { ...word, digits: nextDigits(alive(previous.digits), word.digits) }
  })
  const outgoing = before.words.map((word): Word => {
    const stays = find(words, word.key)
    if (!stays) return { ...word, phase: "leave" }
    if (!word.digits) return { ...word, phase: "hidden" }
    return {
      ...word,
      digits: word.digits.map((digit) => {
        const kept = find(stays.digits, digit.key)
        return { ...digit, phase: kept && kept.text !== digit.text ? "leave" : "hidden" }
      }),
    }
  })

  return [
    ...layers.slice(0, -1),
    { ...before, leaving: true, direction, words: outgoing },
    { id: before.id + 1, leaving: false, direction, words: incoming },
  ].slice(-LAYERS)
}

const oneLayer = (text: string): Layer[] => [{ id: 0, leaving: false, direction: "up", words: toWords(text) }]

const advance = (state: InputMessageState): Partial<InputMessageState> => {
  const { wanted, text, present, layers } = state
  if (!wanted) return { open: false }
  if (!present) return { text: wanted, open: true, present: true, entering: true, layers: oneLayer(wanted) }
  return { text: wanted, open: true, layers: wanted === text ? layers : change(layers, wanted) }
}

const inputMessage = definePrimitive({
  name: "input-message",
  options: { text: "string" },
  state: ({ text = "" }: InputMessageOptions): InputMessageState => ({
    wanted: text,
    text,
    open: text !== "",
    present: text !== "",
    entering: false,
    layers: oneLayer(text),
  }),
  sync: ({ text = "" }) => ({ wanted: text }),
  api: () => ({}),
  slots: (slot) => ({
    root: slot<{}, { layers: Layer[] }>({
      attrs: () => ({ "aria-hidden": "true" }),
      state: ({ layers }) => ({ layers }),
      bind: (el, { store }) => {
        let frame = 0
        /* Once every animation inside settles, drop the old layers (and the row, if it closed). */
        const settle = () => {
          cancelAnimationFrame(frame)
          frame = requestAnimationFrame(async () => {
            const turn = frame
            await Promise.allSettled(el.getAnimations({ subtree: true }).map((animation) => animation.finished))
            if (turn !== frame) return
            const { open, layers } = store.get()
            store.set({ present: open, layers: layers.slice(-1) })
          })
        }
        const follow = () => {
          const state = store.get()
          if (state.wanted === (state.open ? state.text : "")) return
          store.set(advance(state))
          settle()
        }
        follow()
        const stop = store.subscribe(follow)
        return () => {
          stop()
          cancelAnimationFrame(frame)
          frame = 0
        }
      },
    }),
    row: slot({
      present: ({ present }) => present,
      attrs: ({ open, entering }) => ({ ...openAttrs(open), "data-entering": entering ? "" : undefined }),
    }),
    /* Measured, so a message that wraps onto another line grows instead of jumping. */
    frame: slot({
      bind: (el) => {
        const copy = el.firstElementChild
        if (!copy) return
        const observer = new ResizeObserver(([entry]) => el.style.setProperty("--im-height", `${entry.borderBoxSize[0].blockSize}px`))
        observer.observe(copy)
        return () => observer.disconnect()
      },
    }),
  }),
  /* Only the drawing: what is read lives in the Field's description or error. */
  agent: { actions: [] },
})

export { inputMessage, type Layer as InputMessageLayer, type Word as InputMessageWord }
