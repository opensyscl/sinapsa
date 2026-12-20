import { HugeiconsIcon } from "@hugeicons/react";
import {
  Cancel01Icon,
  Facebook01Icon,
  GoogleIcon,
  InstagramIcon,
  MessengerIcon,
  Tick02Icon,
  WhatsappBusinessIcon,
} from "@hugeicons/core-free-icons";
import styles from "./connect.module.css";

export type Provider = "instagram" | "whatsapp" | "facebook" | "messenger" | "google";
export type Tone = Provider | "ok" | "bad" | "muted";

const PROVIDER_ICON = {
  instagram: InstagramIcon,
  whatsapp: WhatsappBusinessIcon,
  facebook: Facebook01Icon,
  messenger: MessengerIcon,
  google: GoogleIcon,
};

export function ProviderIcon({ provider, size = 18 }: { provider: Provider; size?: number }) {
  return <HugeiconsIcon icon={PROVIDER_ICON[provider]} size={size} />;
}

const initial = (s: string | null | undefined) => (s?.trim().replace(/^@/, "")[0] ?? "").toUpperCase();

type Props = {
  appName: string | null;
  /** Logo de la derecha: la red a conectar, o la cuenta ya conectada */
  right: { provider: Provider } | { account: string } | null;
  wire: "idle" | "fast" | "solid" | "broken";
  tone: Tone;
  title: string;
  text: React.ReactNode;
  /** Cambia cuando cambia el estado, para volver a animar el contenido */
  stateKey: string;
  onClose?: () => void;
  children?: React.ReactNode;
};

export function ConnectModal({ appName, right, wire, tone, title, text, stateKey, onClose, children }: Props) {
  const wireClass = { idle: "", fast: styles.fast, solid: styles.solid, broken: styles.broken }[wire];
  const modalClass = [styles.modal, wire === "fast" && styles.waiting, wire === "broken" && styles.shake]
    .filter(Boolean)
    .join(" ");

  return (
    <div key={wire === "broken" ? stateKey : undefined} className={modalClass} data-tone={tone}>
      {onClose && (
        <button type="button" className={styles.close} onClick={onClose} aria-label="Cerrar">
          <HugeiconsIcon icon={Cancel01Icon} size={18} />
        </button>
      )}

      <div className={styles.pair}>
        <div className={`${styles.tile} ${styles.left}`}>
          {initial(appName) || (
            // Sin nombre de app, mostramos el símbolo de Sinapsa
            // eslint-disable-next-line @next/next/no-img-element
            <img src="/brand/sinapsa-simbolo-claro.svg" alt="Sinapsa" className={styles.logo} />
          )}
        </div>
        <svg className={`${styles.wire} ${wireClass}`} viewBox="0 0 76 12" aria-hidden>
          <line className={styles.wireBase} x1="2" y1="6" x2="74" y2="6" />
          <line key={wire} className={styles.wireFlow} x1="2" y1="6" x2="74" y2="6" />
        </svg>
        {!right ? (
          <div className={`${styles.tile} ${styles.right}`}>
            <HugeiconsIcon icon={Cancel01Icon} size={30} />
          </div>
        ) : "provider" in right ? (
          <div className={`${styles.tile} ${styles.right} ${styles[right.provider]}`}>
            <ProviderIcon provider={right.provider} size={38} />
          </div>
        ) : (
          <div className={`${styles.tile} ${styles.right} ${styles.avatar}`}>
            {initial(right.account)}
            <span className={styles.check}>
              <HugeiconsIcon icon={Tick02Icon} size={16} strokeWidth={2.5} />
            </span>
          </div>
        )}
      </div>

      <div key={stateKey} className={styles.content}>
        <h1 className={styles.title}>{title}</h1>
        <p className={styles.text}>{text}</p>
        {children}
      </div>
    </div>
  );
}

export function Actions({ children }: { children: React.ReactNode }) {
  return <div className={styles.actions}>{children}</div>;
}

type BtnProps = React.ButtonHTMLAttributes<HTMLButtonElement> & { variant: "primary" | "secondary" | "quiet" };

export function Btn({ variant, className, ...rest }: BtnProps) {
  return <button type="button" className={`${styles.btn} ${styles[variant]} ${className ?? ""}`} {...rest} />;
}

export function Spinner() {
  return <span className={styles.spin} aria-hidden />;
}

export function Note({ children }: { children: React.ReactNode }) {
  return <p className={styles.note}>{children}</p>;
}
