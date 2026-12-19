import { HugeiconsIcon } from "@hugeicons/react";
import {
  AlertCircleIcon,
  CheckmarkCircle01Icon,
  Clock01Icon,
  FacebookIcon,
  InstagramIcon,
  WhatsappBusinessIcon,
} from "@hugeicons/core-free-icons";
import { Badge } from "@/components/ui/Badge";
import type { Channel } from "@/lib/queries/channels";

export const channelIcon = {
  whatsapp: WhatsappBusinessIcon,
  instagram: InstagramIcon,
  messenger: FacebookIcon,
} as const;

export const channelTypeLabel = {
  whatsapp: "WhatsApp Business",
  instagram: "Instagram",
  messenger: "Messenger",
} as const;

// Qué es el external_id según el canal
export const externalIdLabel = {
  whatsapp: "phone_number_id",
  instagram: "ID de Instagram",
  messenger: "ID de página",
} as const;

const CONNECTED_VIA: Record<string, string> = {
  instagram_login: "Inicio de sesión con Instagram",
  facebook_login_for_business: "Inicio de sesión con Facebook",
  embedded_signup: "Registro integrado de WhatsApp Business",
  manual: "Token manual",
};

export const connectedViaLabel = (c: Channel) => {
  const via = c.config?.connected_via;
  return typeof via === "string" ? (CONNECTED_VIA[via] ?? via) : "Sin dato";
};

export function ChannelStatusBadge({ status }: { status: Channel["status"] }) {
  if (status === "connected")
    return (
      <Badge tone="positive">
        <HugeiconsIcon icon={CheckmarkCircle01Icon} size={12} />
        Conectado
      </Badge>
    );
  if (status === "error")
    return (
      <Badge tone="destructive">
        <HugeiconsIcon icon={AlertCircleIcon} size={12} />
        Error
      </Badge>
    );
  if (status === "pending")
    return (
      <Badge tone="warning">
        <HugeiconsIcon icon={Clock01Icon} size={12} />
        Pendiente
      </Badge>
    );
  return <Badge tone="neutral">Desconectado</Badge>;
}
