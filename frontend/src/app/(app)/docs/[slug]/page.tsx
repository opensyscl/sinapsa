import fs from "node:fs/promises";
import path from "node:path";
import Link from "next/link";
import { notFound } from "next/navigation";
import { HugeiconsIcon } from "@hugeicons/react";
import { ArrowLeft01Icon, Book01Icon } from "@hugeicons/core-free-icons";
import { MarkdownView } from "@/components/docs/MarkdownView";

// `content/docs/` va dentro del frontend y se incluye en el build; `docs/` del repo solo existe en local
const DOC_INDEX: Record<string, { file: string; title: string }> = {
  "integracion-instagram": {
    file: "integracion-instagram.md",
    title: "Integrar Instagram en tu app",
  },
  "integracion-whatsapp-business": {
    file: "integracion-whatsapp-business.md",
    title: "Integrar WhatsApp Business en tu app",
  },
  "integracion-messenger": {
    file: "integracion-messenger.md",
    title: "Integrar Messenger en tu app",
  },
  // Interno: no sale en el índice de /docs
  "app-review-instagram": {
    file: "app-review-instagram.md",
    title: "App Review de Instagram: permisos y videos",
  },
  roadmap: {
    file: "roadmap.md",
    title: "Hoja de ruta",
  },
  "meta-setup": {
    file: "META_SETUP.md",
    title: "Manual Meta para Sinapsa",
  },
};

const DOC_DIRS = ["content/docs", "../docs"];

export function generateStaticParams() {
  return Object.keys(DOC_INDEX).map((slug) => ({ slug }));
}

/**
 * Renderiza un manual MD desde el directorio `docs/` del repo.
 * Server Component — lee el archivo en build/request time.
 */
export default async function DocPage({
  params,
}: {
  params: Promise<{ slug: string }>;
}) {
  const { slug } = await params;
  const meta = DOC_INDEX[slug];
  if (!meta) {
    notFound();
  }

  // process.cwd() en next dev/build = directorio frontend
  let source = "";
  for (const dir of DOC_DIRS) {
    source = await fs.readFile(path.resolve(process.cwd(), dir, meta.file), "utf-8").catch(() => "");
    if (source) break;
  }
  if (!source) notFound();

  return (
    <main className="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-7 px-[clamp(1rem,3vw,2rem)] pt-7 pb-16">
      <div className="space-y-1">
        <Link
          href="/docs"
          className="inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
        >
          <HugeiconsIcon icon={ArrowLeft01Icon} size={12} />
          Volver a manuales
        </Link>
        <div className="flex items-center gap-2 pt-2 text-xs font-medium uppercase tracking-wider text-muted-foreground">
          <HugeiconsIcon icon={Book01Icon} size={14} />
          Documentación
        </div>
      </div>

      <article>
        <MarkdownView source={source} />
      </article>
    </main>
  );
}
