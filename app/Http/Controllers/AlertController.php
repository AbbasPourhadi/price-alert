<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAlertRequest;
use App\Http\Resources\AlertResource;
use App\Models\Alert;
use App\Services\AlertService;
use App\Support\MockUser;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class AlertController extends Controller
{
    public function __construct(private readonly AlertService $service) {}

    public function index(): AnonymousResourceCollection
    {
        $userId = MockUser::ID;
        $alerts = $this->service->list($userId);

        return AlertResource::collection($alerts);
    }

    public function store(StoreAlertRequest $request): AlertResource
    {
        $userId = MockUser::ID;
        $alert = $this->service->create($userId, $request);

        return AlertResource::make($alert);
    }

    public function destroy(Alert $alert): Response
    {
        $this->service->delete(MockUser::ID, $alert);

        return response()->noContent();
    }
}
