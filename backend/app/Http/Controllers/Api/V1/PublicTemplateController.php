<?php

namespace App\Http\Controllers\Api\V1;

use App\Channels\Enums\ChannelType;
use App\Channels\WhatsAppCloud\Services\WhatsAppTemplateCreateService;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\WaTemplateResource;
use App\Jobs\SyncWaTemplatesJob;
use App\Models\Channel;
use App\Models\WaTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Plantillas de WhatsApp Business por API pública (las únicas que se pueden mandar pasadas 24 h).
 *
 *   GET    /v1/channels/{channel}/templates        templates:read   (?status=&language=&name=)
 *   GET    /v1/templates/{template}                templates:read
 *   POST   /v1/channels/{channel}/templates        templates:write  → 201, queda PENDING
 *   POST   /v1/channels/{channel}/templates/sync   templates:write  → 202, trae de Meta las creadas fuera
 *   DELETE /v1/templates/{template}                templates:write
 *
 * La aprobación o el rechazo llegan por webhook `template.status_updated`.
 * Crear y borrar llaman a Meta en la petición: el integrador necesita saber al momento si Meta la aceptó.
 */
class PublicTemplateController extends Controller
{
    public function index(Request $request, Channel $channel): JsonResponse
    {
        $this->assertWhatsApp($request, $channel);

        $q = WaTemplate::withoutGlobalScopes()
            ->where('channel_id', $channel->id)
            ->orderBy('name')
            ->orderBy('language');

        if ($status = $request->string('status')->upper()->toString()) {
            $q->where('status', $status);
        }
        if ($language = $request->string('language')->toString()) {
            $q->where('language', $language);
        }
        if ($name = $request->string('name')->toString()) {
            $q->where('name', $name);
        }

        return response()->json(['data' => WaTemplateResource::collection($q->get())]);
    }

    public function show(Request $request, WaTemplate $template): JsonResponse
    {
        $this->assertOwn($request, $template);

        return response()->json(['template' => new WaTemplateResource($template)]);
    }

    public function store(Request $request, Channel $channel, WhatsAppTemplateCreateService $service): JsonResponse
    {
        $this->assertWhatsApp($request, $channel, connected: true);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'regex:/^[a-z0-9_]{1,512}$/'],
            'language' => ['required', 'string', 'max:16'],
            'category' => ['required', Rule::in(TemplateController::CATEGORIES)],
            'components' => ['required', 'array', 'list', 'min:1'],
            'components.*.type' => ['required', 'string', Rule::in(['BODY', 'HEADER', 'FOOTER', 'BUTTONS'])],
            'components.*.text' => ['nullable', 'string', 'max:1024'],
        ]);
        if ($validator->fails()) {
            throw ApiException::invalidRequest('invalid_request', $validator->errors()->first(), $validator->errors()->keys()[0] ?? null);
        }

        // validated() recortaría format, example y buttons: los componentes van tal cual a Meta
        $components = (array) $request->input('components');
        if (! collect($components)->contains(fn ($c) => ($c['type'] ?? null) === 'BODY')) {
            throw ApiException::invalidRequest('missing_body_component', 'Templates require one BODY component.', 'components');
        }

        $template = $service->create(
            channel: $channel,
            name: $request->input('name'),
            language: $request->input('language'),
            category: $request->input('category'),
            components: $components,
        );

        return response()->json(['template' => new WaTemplateResource($template)], 201);
    }

    public function sync(Request $request, Channel $channel): JsonResponse
    {
        $this->assertWhatsApp($request, $channel, connected: true);

        SyncWaTemplatesJob::dispatch($channel->id)->onQueue(config('sinapsa.queues.inbound'));

        return response()->json(['object' => 'template_sync', 'channel_id' => $channel->id, 'status' => 'queued'], 202);
    }

    public function destroy(Request $request, WaTemplate $template, WhatsAppTemplateCreateService $service): JsonResponse
    {
        $this->assertOwn($request, $template);

        if (! $service->delete($template)) {
            throw new ApiException(ApiException::TYPE_API, 'meta_rejected_delete', 'Meta did not delete the template. Try again later.', status: 502);
        }

        return response()->json(['id' => $template->id, 'object' => 'template', 'deleted' => true]);
    }

    protected function assertWhatsApp(Request $request, Channel $channel, bool $connected = false): void
    {
        if ($channel->workspace_id !== $request->user()->workspace_id) {
            throw ApiException::permission('not_found', 'Channel not found in this workspace.');
        }
        if ($channel->type !== ChannelType::WhatsApp->value) {
            throw ApiException::invalidRequest('channel_type_not_supported', 'Templates only exist on WhatsApp Business channels.', 'channel');
        }
        if ($connected && ! $channel->isConnected()) {
            throw ApiException::invalidRequest('channel_not_connected', 'The channel is not connected. Ask the user to reconnect it.', 'channel');
        }
    }

    protected function assertOwn(Request $request, WaTemplate $template): void
    {
        if ($template->workspace_id !== $request->user()->workspace_id) {
            throw ApiException::permission('not_found', 'Template not found in this workspace.');
        }
    }
}
