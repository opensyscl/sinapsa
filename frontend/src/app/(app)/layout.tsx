import { AuthGuard } from "@/components/AuthGuard";
import { Sidebar } from "@/components/Sidebar";

/**
 * Shell del panel ("framed sheet" oscuro, como la ventana de conexión): el menú
 * vive en el marco casi negro y cada pantalla en una hoja #0f0f11 inset 8px.
 */
export default function AppLayout({ children }: { children: React.ReactNode }) {
  return (
    <AuthGuard>
      <div className="theme-panel flex min-h-dvh flex-1 flex-col bg-frame md:flex-row">
        <Sidebar />
        <div className="flex min-w-0 flex-1 flex-col bg-background md:my-2 md:mr-2 md:rounded-3xl md:shadow-[0_0_0_1px_rgba(255,255,255,0.06),0_40px_100px_rgba(0,0,0,0.6)]">
          {children}
        </div>
      </div>
    </AuthGuard>
  );
}
