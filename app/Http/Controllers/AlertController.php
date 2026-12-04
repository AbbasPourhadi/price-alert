<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAlertRequest;
use App\Http\Resources\AlertResource;
use App\Models\Alert;
use App\Models\User;
use App\Services\AlertService;
use App\Support\MockUser;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AlertController extends Controller
{
    public function __construct(private readonly AlertService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $alerts = $this->service->list($this->demoUserId($request));

        return AlertResource::collection($alerts);
    }

    public function store(StoreAlertRequest $request): AlertResource
    {
        $alert = $this->service->create($this->demoUserId($request), $request);

        return AlertResource::make($alert);
    }

    public function destroy(Request $request, Alert $alert): Response
    {
        $this->service->delete($this->demoUserId($request), $alert);

        return response()->noContent();
    }

    private function demoUserId(Request $request): int
    {
        $email = match ($request->header('X-Demo-User', 'first')) {
            'first' => MockUser::EMAIL,
            'second' => MockUser::SECOND_EMAIL,
            default => abort(404),
        };

        return User::query()->where('email', $email)->firstOrFail(['id'])->id;
    }
}
