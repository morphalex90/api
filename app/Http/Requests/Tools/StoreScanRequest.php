<?php

declare(strict_types=1);

namespace App\Http\Requests\Tools;

use App\Services\Tools\PageFetcher;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreScanRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'max:255', 'url:https'],
            'auth_username' => ['nullable', 'string', 'max:255', 'required_with:auth_password'],
            'auth_password' => ['nullable', 'string', 'max:255', 'required_with:auth_username'],
            'user_agent' => ['nullable', 'string', Rule::in(array_keys(PageFetcher::USER_AGENTS))],
        ];
    }

    /**
     * @return key-of<PageFetcher::USER_AGENTS>
     */
    public function userAgent(): string
    {
        /** @var key-of<PageFetcher::USER_AGENTS> */
        return $this->filled('user_agent') ? $this->string('user_agent')->toString() : 'default';
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public function basicAuth(): ?array
    {
        $username = $this->string('auth_username')->toString();
        $password = $this->string('auth_password')->toString();

        return $username !== '' && $password !== '' ? [$username, $password] : null;
    }
}
