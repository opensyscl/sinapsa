import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api } from "@/lib/api";

export type IgMedia = {
  id: string;
  type: "IMAGE" | "VIDEO" | "CAROUSEL_ALBUM" | null;
  product_type: string | null;
  caption: string | null;
  media_url: string | null;
  thumbnail_url: string | null;
  permalink: string | null;
  comments_count: number | null;
  like_count: number | null;
  published_at: string | null;
};

export type IgComment = {
  id: number;
  channel_id: number;
  direction: "inbound" | "outbound";
  status: "received" | "queued" | "sent" | "failed";
  external_id: string | null;
  parent_id: number | null;
  parent_external_id: string | null;
  media: { id: string; type: string | null } | null;
  author: { id: string | null; username: string | null } | null;
  text: string | null;
  hidden: boolean;
  deleted: boolean;
  error_message: string | null;
  commented_at: string | null;
  created_at: string;
};

export type AccountInsights = {
  since: string;
  until: string;
  profile: { followers_count?: number; follows_count?: number; media_count?: number } | null;
  metrics: Record<string, number | null>;
  followers: { date: string; value: number | null }[] | null;
  unavailable: string[];
};

export type MediaInsights = {
  media: { id: string; type: string | null; product_type: string | null };
  metrics: Record<string, number | null>;
  unavailable: string[];
};

export type PublicationType = "image" | "carousel" | "reel" | "story";

export type Publication = {
  id: number;
  type: PublicationType;
  caption: string | null;
  media: { type: "image" | "video"; url: string }[];
  status: "queued" | "processing" | "published" | "failed";
  permalink: string | null;
  error: { code: string; message: string } | null;
  created_at: string;
  published_at: string | null;
};

const keys = {
  media: (ch: number) => ["instagram", ch, "media"] as const,
  comments: (ch: number, media: string) => ["instagram", ch, "comments", media] as const,
  insights: (ch: number, days: number) => ["instagram", ch, "insights", days] as const,
  mediaInsights: (ch: number, media: string) => ["instagram", ch, "media-insights", media] as const,
  publications: (ch: number) => ["instagram", ch, "publications"] as const,
};

/** Mensaje de error de la API de Sinapsa ({ error: { message } }) o de validación ({ message }). */
export function apiErrorMessage(e: unknown, fallback: string): string {
  const data = (e as { response?: { data?: { error?: { message?: string }; message?: string } } }).response?.data;
  return data?.error?.message ?? data?.message ?? fallback;
}

export function useIgMedia(channelId: number | undefined) {
  return useQuery({
    queryKey: keys.media(channelId ?? 0),
    enabled: !!channelId,
    queryFn: async () => {
      const { data } = await api.get<{ data: IgMedia[] }>(`/api/v1/channels/${channelId}/media`, { params: { limit: 24 } });
      return data.data;
    },
  });
}

export function useIgComments(channelId: number, mediaId: string | null) {
  return useQuery({
    queryKey: keys.comments(channelId, mediaId ?? ""),
    enabled: !!mediaId,
    // Los comentarios nuevos llegan por webhook; las acciones quedan en cola unos segundos
    refetchInterval: 5000,
    queryFn: async () => {
      const { data } = await api.get<{ data: IgComment[] }>("/api/v1/comments", {
        params: { channel_id: channelId, media_id: mediaId, limit: 200 },
      });
      return data.data;
    },
  });
}

export function useCommentAction(channelId: number, mediaId: string) {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: async (a: { id: number; action: "reply" | "hide" | "show" | "delete"; text?: string }) => {
      if (a.action === "reply") return api.post(`/api/v1/comments/${a.id}/reply`, { text: a.text });
      if (a.action === "delete") return api.delete(`/api/v1/comments/${a.id}`);
      return api.post(`/api/v1/comments/${a.id}/hide`, { hidden: a.action === "hide" });
    },
    onSettled: () => qc.invalidateQueries({ queryKey: keys.comments(channelId, mediaId) }),
  });
}

export function useAccountInsights(channelId: number | undefined, days: number) {
  return useQuery({
    queryKey: keys.insights(channelId ?? 0, days),
    enabled: !!channelId,
    retry: false,
    queryFn: async () => {
      const until = new Date();
      const since = new Date(until.getTime() - (days - 1) * 86_400_000);
      const iso = (d: Date) => d.toISOString().slice(0, 10);
      const { data } = await api.get<AccountInsights>(`/api/v1/channels/${channelId}/insights`, {
        params: { since: iso(since), until: iso(until) },
      });
      return data;
    },
  });
}

export function useMediaInsights(channelId: number, mediaId: string | null, enabled: boolean) {
  return useQuery({
    queryKey: keys.mediaInsights(channelId, mediaId ?? ""),
    enabled: enabled && !!mediaId,
    retry: false,
    queryFn: async () => {
      const { data } = await api.get<MediaInsights>(`/api/v1/channels/${channelId}/media/${mediaId}/insights`);
      return data;
    },
  });
}

export function usePublications(channelId: number | undefined) {
  return useQuery({
    queryKey: keys.publications(channelId ?? 0),
    enabled: !!channelId,
    // Mientras haya alguna en cola, Instagram la está procesando: preguntar seguido
    refetchInterval: (q) =>
      q.state.data?.some((p) => p.status === "queued" || p.status === "processing") ? 3000 : false,
    queryFn: async () => {
      const { data } = await api.get<{ data: Publication[] }>("/api/v1/publications", {
        params: { channel_id: channelId, limit: 20 },
      });
      return data.data;
    },
  });
}

export async function uploadFile(file: File): Promise<{ url: string; type: "image" | "video" }> {
  const form = new FormData();
  form.append("file", file);
  const { data } = await api.post<{ url: string; type: "image" | "video" }>("/api/v1/uploads", form, {
    headers: { "Content-Type": "multipart/form-data" },
  });
  return data;
}

export function usePublish(channelId: number) {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: async (body: { type: PublicationType; caption?: string; media: { type: "image" | "video"; url: string }[] }) => {
      const { data } = await api.post<Publication>(`/api/v1/channels/${channelId}/publications`, body);
      return data;
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: keys.publications(channelId) });
      qc.invalidateQueries({ queryKey: keys.media(channelId) });
    },
  });
}
