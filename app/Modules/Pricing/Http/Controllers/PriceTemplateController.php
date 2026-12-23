<?php

declare(strict_types=1);

namespace Nabilet\Modules\Pricing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\Pricing\Services\PriceTemplateService;

/**
 * Тарифные шаблоны организации: список, сохранение текущих цен сеанса,
 * применение к сеансу и удаление. Доступ — только администратор организации.
 */
final class PriceTemplateController extends Controller
{
    public function __construct(
        private readonly PriceTemplateService $templates,
        private readonly OrganizationContext $context,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->templates->all($this->organizationId())]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'session_id' => ['required', 'integer', 'min:1'],
        ]);

        $template = $this->templates->saveFromSession(
            $this->organizationId(),
            (string) $data['name'],
            (int) $data['session_id'],
        );

        return response()->json(['data' => $template], 201);
    }

    public function apply(Request $request, string $template): JsonResponse
    {
        $data = $request->validate([
            'session_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json([
            'data' => $this->templates->apply(
                $this->organizationId(),
                $template,
                (int) $data['session_id'],
            ),
        ]);
    }

    public function copy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source_session_id' => ['required', 'integer', 'min:1'],
            'target_session_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json([
            'data' => $this->templates->copyFromSession(
                $this->organizationId(),
                (int) $data['source_session_id'],
                (int) $data['target_session_id'],
            ),
        ]);
    }

    public function destroy(string $template): JsonResponse
    {
        $this->templates->delete($this->organizationId(), $template);

        return response()->json(null, 204);
    }

    private function organizationId(): int
    {
        $id = $this->context->idOrNull();
        if ($id === null) {
            throw new ValidationError(['organization_id' => ['Нет организации для работы с тарифами.']]);
        }

        return $id;
    }
}
