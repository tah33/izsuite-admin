<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListFeatureFlagsRequest;
use App\Http\Requests\Admin\SaveFeatureFlagRequest;
use App\Http\Requests\Admin\SwitchFeatureFlagRequest;
use App\Services\Admin\FeatureFlagAdminService;
use Illuminate\Http\Request;

/** Admin > Feature Flags (Doc 15 section 15.12 - Phase E1): the app's features, each on for everyone or as its flag says, with an emergency off switch. */
class FeatureFlagController extends Controller
{
    public function __construct(
        protected FeatureFlagAdminService $flags,
    ) {}

    public function index(ListFeatureFlagsRequest $request)
    {
        try {
            return view('admin.feature-flags.index', ['rows' => $this->flags->rows($request->validated())]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** A flag for one of the features, from its row: ?feature=its key. */
    public function create(Request $request)
    {
        try {
            return view('admin.feature-flags.create', $this->flags->form(key: $request->string('feature')->toString()));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveFeatureFlagRequest $request)
    {
        try {
            $flag = $this->flags->create($request->validated(), $request->user());

            return $this->adminSuccess($request, "Feature flag {$flag->key} is added, {$flag->status}.", route('admin.feature-flags.index'));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function edit(int $id)
    {
        try {
            return view('admin.feature-flags.edit', $this->flags->form($id));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveFeatureFlagRequest $request, int $id)
    {
        try {
            $flag = $this->flags->update($id, $request->validated(), $request->user());

            return $this->adminSuccess($request, "Feature flag {$flag->key} is saved, {$flag->status}.", route('admin.feature-flags.index'));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function switch(SwitchFeatureFlagRequest $request, string $key)
    {
        try {
            $flag = $this->flags->switch($key, $request->boolean('on'), $request->user());

            return $this->adminSuccess($request, "{$flag->name} is {$flag->status} everywhere its flag reaches, from now.", route('admin.feature-flags.index'));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id)
    {
        try {
            return $this->adminSuccess($request, $this->flags->delete($id, $request->user()), route('admin.feature-flags.index'));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
