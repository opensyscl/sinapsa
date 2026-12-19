import { AuthGuard } from "@/components/AuthGuard";
import { Sidebar, Topbar } from "@/components/Sidebar";

/**
 * Shell del panel con el estilo de ui.hanami (plantilla Backroom, "inset"): el menú vive en el
 * marco y cada pantalla en una hoja elevada con anillo fino, barra superior con migas arriba.
 */
export default function AppLayout({ children }: { children: React.ReactNode }) {
  return (
    <AuthGuard>
      <div className="theme-panel flex min-h-dvh flex-1 flex-col bg-frame md:flex-row">
        <Sidebar />
        <div className="flex min-w-0 flex-1 flex-col bg-background md:my-2 md:mr-2 md:min-h-[calc(100dvh-1rem)] md:rounded-[14px] md:shadow-[0_0_0_1px_rgb(255_255_255/0.07)]">
          <Topbar />
          {children}
        </div>
      </div>
    </AuthGuard>
  );
}
