"use client";

import { useEffect, useState } from "react";
import { toast } from "sonner";
import {
  Dialog,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/Dialog";
import { Button } from "@/components/ui/Button";
import { FieldError, Input, Label } from "@/components/ui/Input";
import { useRevokeApiToken, useUpdateApiToken, type ApiToken } from "@/lib/queries/api-tokens";
import { SCOPE_DEFINITIONS } from "@/components/developers/CreateTokenDialog";

/** Cambiar nombre y permisos de una clave, o revocarla. La clave en sí no cambia. */
export function EditTokenDialog({ token, onClose }: { token: ApiToken | null; onClose: () => void }) {
  const update = useUpdateApiToken();
  const revoke = useRevokeApiToken();
  const [name, setName] = useState("");
  const [scopes, setScopes] = useState<string[]>([]);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (token) {
      setName(token.name);
      setScopes(token.scopes);
      setError(null);
    }
  }, [token]);

  if (!token) return null;

  const toggle = (scope: string) =>
    setScopes((cur) => (cur.includes(scope) ? cur.filter((s) => s !== scope) : [...cur, scope]));

  const save = () => {
    if (name.trim().length < 2) return setError("Nombre muy corto");
    if (!scopes.length) return setError("Elige al menos un permiso");
    update.mutate(
      { id: token.id, name: name.trim(), scopes },
      {
        onSuccess: () => {
          toast.success("Clave actualizada");
          onClose();
        },
        onError: (err) => {
          const e = err as { response?: { data?: { message?: string } } };
          setError(e.response?.data?.message ?? "No se pudo guardar");
        },
      },
    );
  };

  return (
    <Dialog open={!!token} onClose={onClose} className="max-w-xl">
      <DialogHeader>
        <DialogTitle>Editar clave</DialogTitle>
        <DialogDescription>
          Cambia el nombre o los permisos. La clave sigue siendo la misma: tu app no tiene que cambiar nada.
        </DialogDescription>
      </DialogHeader>

      <div className="space-y-4">
        <div className="space-y-2">
          <Label htmlFor="edit-name">Nombre</Label>
          <Input id="edit-name" value={name} onChange={(e) => setName(e.target.value)} maxLength={120} />
        </div>

        <div className="space-y-2">
          <Label>Permisos</Label>
          <div className="max-h-72 space-y-1 overflow-y-auto rounded-[14px] bg-muted p-2">
            {SCOPE_DEFINITIONS.map((s) => (
              <label key={s.value} className="flex cursor-pointer items-start gap-3 rounded-[10px] px-2 py-1.5 hover:bg-accent">
                <input type="checkbox" checked={scopes.includes(s.value)} onChange={() => toggle(s.value)} className="mt-1" />
                <div className="min-w-0 flex-1">
                  <code className="text-sm">{s.label}</code>
                  <div className="text-xs text-muted-foreground">{s.helper}</div>
                </div>
              </label>
            ))}
          </div>
        </div>
        <FieldError message={error ?? undefined} />
      </div>

      <DialogFooter className="sm:justify-between">
        <Button
          type="button"
          variant="ghost"
          className="text-destructive"
          disabled={revoke.isPending}
          onClick={() => {
            if (!confirm(`¿Revocar "${token.name}"? Las llamadas con esta clave van a responder 401 y no se puede deshacer.`)) return;
            revoke.mutate(token.id, {
              onSuccess: () => {
                toast.success("Clave revocada");
                onClose();
              },
            });
          }}
        >
          Revocar clave
        </Button>
        <div className="flex gap-2">
          <Button type="button" variant="outline" onClick={onClose}>
            Cancelar
          </Button>
          <Button type="button" onClick={save} disabled={update.isPending}>
            {update.isPending ? "Guardando…" : "Guardar"}
          </Button>
        </div>
      </DialogFooter>
    </Dialog>
  );
}
