import { Figtree } from "next/font/google";
import styles from "./connect.module.css";

// La ventana de conexión la ven los usuarios de nuestros clientes: oscura y con su propia fuente
const figtree = Figtree({ subsets: ["latin"], weight: ["400", "500", "600"] });

export default function ConnectLayout({ children }: { children: React.ReactNode }) {
  return <main className={`${styles.page} ${figtree.className}`}>{children}</main>;
}
