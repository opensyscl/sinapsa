<!-- BEGIN:nextjs-agent-rules -->
# This is NOT the Next.js you know

This version (16.x) has breaking changes — APIs, conventions, and file structure may differ from your training data. When in doubt, read the relevant guide in `node_modules/next/dist/docs/` before writing code. Heed deprecation notices.
<!-- END:nextjs-agent-rules -->

# Sinapsa frontend — convenciones

- **Tipografía:** Euclid Circular B servida desde `/public/fonts/`. Nada de Geist, Inter, Arial. Cargada vía `@font-face` en [globals.css](src/app/globals.css).
- **Iconos:** SOLO `@hugeicons/react` + `@hugeicons/core-free-icons`. Nunca Lucide, Heroicons o emojis.
- **Panel:** estilo de la plantilla Backroom de ui.hanami ("inset"). La clase `.theme-panel` del layout cambia los tokens: marco `#0e0e0e` (`bg-frame`) con el menú, hoja `#151515` `rounded-[14px]` con anillo fino `0_0_0_1px_rgb(255_255_255/0.07)` y barra superior con migas (espacio de trabajo › pantalla). Contenido centrado hasta 1280px, título 24px, ritmo de 28px (`Page`, `PageHeader`, `Section` en [components/app/Page.tsx](src/components/app/Page.tsx)). Cards `rounded-[18px] bg-card` (`#1c1c1c`) con el mismo anillo ([Card.tsx](src/components/ui/Card.tsx)); listas y tablas van dentro de una card con filas `divide-rule`. Pestañas segmentadas: pista `bg-muted rounded-[12px] p-[3px]`, activa `bg-accent`. Ítem activo del menú `bg-accent`. Etiquetas `rounded-md`, nunca pills. `--data` (teal) solo para la serie principal de un gráfico. Cifras en `tabular-nums`.
- **Landing y páginas públicas:** cards `rounded-3xl` como antes.
- **Botones:** `rounded-xl`. Primario claro sobre oscuro (`bg-primary text-primary-foreground`), secundario `bg-secondary`. Nada de look "AI button".
- **Componentes base (ui.hanami):** `Button`, `Input` y `Dialog` de `components/ui/` envuelven los de [ui.hanami](src/components/ui-hanami/) (UI SDK `@ui-sdk/react` con movimiento). Se usan igual que antes (`variant`, `size`, `open` + `onClose`, `register` de RHF); las medidas de Sinapsa van por las variables `--button-*`, `--input-*` y `--dialog-width`. El `onClick` del Button recibe `(event, details)` y si devuelve una Promise el botón queda en espera. Los `dark:` de hanami se activan dentro de `.theme-panel` (`@custom-variant dark` en globals.css). El contenido del Dialog va al top layer, fuera del layout, por eso lleva su propio `.theme-panel`. Para un Link con aspecto de botón, `buttonVariants`. Componentes nuevos: `npx shadcn add http://localhost:4640/r/<nombre>.json` dentro del contenedor y envolver en `components/ui/`.
- **Tema:** el panel es oscuro (`.theme-panel`); landing, login y páginas legales siguen en claro (`:root`). Usar siempre tokens, nunca colores fijos, para que sirvan en los dos. Verde solo positivo, rojo solo negativo. Variables CSS en [globals.css](src/app/globals.css).
- **Estado:** [TanStack Query](src/components/Providers.tsx) para server state, [Zustand persist](src/store/auth.ts) para auth. Nada de Redux ni Context para datos del servidor.
- **API client:** [lib/api.ts](src/lib/api.ts) (axios + bearer token desde Zustand persist). Nunca llamar a `fetch` raw para endpoints autenticados.
- **Formularios:** RHF + Zod. Patrón con `z.input` / `z.output` + `useForm<FormInput, unknown, FormData>` (cuando se usen `z.coerce`).
- **Rutas:** segmentos `(auth)` para login/registro y `(app)` para dashboard autenticado. `(public)/p/[slug]` para escaparates futuros.
- **API base URL:** `process.env.NEXT_PUBLIC_API_URL` (en Docker `http://localhost:48000`).

## Colores y tokens disponibles

`bg-background`, `bg-foreground`, `bg-muted`, `bg-primary`, `bg-secondary`, `bg-accent`, `bg-positive`, `bg-warning`, `bg-destructive` y sus `text-*-foreground` correspondientes. Borde por defecto: `border-border`.
