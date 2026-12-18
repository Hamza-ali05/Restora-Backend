<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportMessage;
use App\Support\InputRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContactController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', ...InputRules::name(), 'max:150'],
            'email' => ['required', ...InputRules::email()],
            'message' => ['required', 'string', 'max:5000'],
        ], [
            'name.regex' => InputRules::NAME_MESSAGE,
            'email.regex' => InputRules::EMAIL_MESSAGE,
        ]);

        // Always persist platform contact submissions for the support inbox.
        $message = SupportMessage::query()->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'message' => $data['message'],
            'status' => 'new',
            'tenant_id' => null,
        ]);

        return response()->json([
            'message' => 'Thank you. Your message has been received.',
            'id' => $message->id,
        ], 201);
    }
}
