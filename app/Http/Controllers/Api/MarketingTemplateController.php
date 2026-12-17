<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\ListMarketingTemplatesRequest;
use App\Http\Requests\Api\Marketing\ListMarketingTemplateVersionsRequest;
use App\Http\Requests\Api\Marketing\PreviewMarketingTemplateRequest;
use App\Http\Requests\Api\Marketing\SaveMarketingTemplateLanguageRequest;
use App\Http\Requests\Api\Marketing\SaveMarketingTemplateRequest;
use App\Http\Resources\Marketing\MarketingTemplateOptionsResource;
use App\Http\Resources\Marketing\MarketingTemplatePreviewResource;
use App\Http\Resources\Marketing\MarketingTemplateResource;
use App\Http\Resources\Marketing\MarketingTemplateVersionResource;
use App\Services\Api\Marketing\MarketingTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Marketing's e-mail templates (Doc 21 Phase C1a): listed, seen, previewed
 * and their versions read with View Marketing; added, written, renamed, made
 * active or inactive and deleted under Manage Templates.
 */
class MarketingTemplateController extends Controller
{
    public function __construct(
        protected MarketingTemplateService $templateService,
    ) {}

    public function index(ListMarketingTemplatesRequest $request): JsonResponse
    {
        try {
            $page = $this->templateService->list($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => MarketingTemplateResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase C1b: what a new template starts from - Marketing's language and sender. */
    public function options(Request $request): JsonResponse
    {
        try {
            $options = $this->templateService->options($this->currentWorkspace($request));

            return response()->json(['data' => new MarketingTemplateOptionsResource($options)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $template = $this->templateService->find($this->currentWorkspace($request), $id);

            return response()->json(['data' => MarketingTemplateResource::detailed($template)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveMarketingTemplateRequest $request): JsonResponse
    {
        try {
            $template = $this->templateService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Template added.', 'data' => MarketingTemplateResource::detailed($template)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveMarketingTemplateRequest $request, int $id): JsonResponse
    {
        try {
            $template = $this->templateService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Template saved.', 'data' => MarketingTemplateResource::detailed($template)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function saveLanguage(SaveMarketingTemplateLanguageRequest $request, int $id, string $language): JsonResponse
    {
        try {
            $template = $this->templateService->saveLanguage($this->currentWorkspace($request), $request->user(), $id, $language, $request->validated());

            return response()->json(['message' => 'Saved.', 'data' => MarketingTemplateResource::detailed($template)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function removeLanguage(Request $request, int $id, string $language): JsonResponse
    {
        try {
            $template = $this->templateService->removeLanguage($this->currentWorkspace($request), $request->user(), $id, $language);

            return response()->json(['message' => 'Language removed, with its versions.', 'data' => MarketingTemplateResource::detailed($template)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->templateService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Template deleted.']);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function versions(ListMarketingTemplateVersionsRequest $request, int $id): JsonResponse
    {
        try {
            $page = $this->templateService->versions($this->currentWorkspace($request), $id, $request->validated('language'), (int) $request->validated('page', 1));

            return response()->json([
                'data'       => MarketingTemplateVersionResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function version(Request $request, int $id, int $versionId): JsonResponse
    {
        try {
            $version = $this->templateService->version($this->currentWorkspace($request), $id, $versionId);

            return response()->json(['data' => (new MarketingTemplateVersionResource($version))->full()]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function preview(PreviewMarketingTemplateRequest $request, int $id): JsonResponse
    {
        try {
            $preview = $this->templateService->preview($this->currentWorkspace($request), $id, $request->validated());

            return response()->json(['data' => new MarketingTemplatePreviewResource($preview)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
