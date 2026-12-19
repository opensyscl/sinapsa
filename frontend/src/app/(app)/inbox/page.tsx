"use client";

import { useState } from "react";
import { ConversationList } from "@/components/inbox/ConversationList";
import { MessageThread } from "@/components/inbox/MessageThread";
import { ContactPanel } from "@/components/inbox/ContactPanel";
import { useRealtimeInbox } from "@/lib/queries/realtime-inbox";
import { useAuth } from "@/store/auth";

export default function InboxPage() {
  const workspaceId = useAuth((s) => s.user?.workspace_id ?? null);
  const [selectedId, setSelectedId] = useState<number | null>(null);

  // Suscribe a Reverb en private-workspace.{id}.inbox
  useRealtimeInbox(workspaceId);

  return (
    <main className="flex h-[calc(100dvh-3.5rem)] w-full flex-1 overflow-hidden md:h-[calc(100dvh-4.5rem)]">
      <ConversationList
        selectedId={selectedId}
        onSelect={(c) => setSelectedId(c.id)}
      />
      <MessageThread conversationId={selectedId} />
      <ContactPanel conversationId={selectedId} />
    </main>
  );
}
