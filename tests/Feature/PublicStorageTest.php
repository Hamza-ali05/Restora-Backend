<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicStorageTest extends TestCase
{
    public function test_public_files_are_served_without_symlink_and_private_files_are_not(): void
    {
        $path = 'tenant-logos/test-'.Str::random(12).'.txt';
        $private = 'test-'.Str::random(12).'.txt';

        try {
            Storage::disk('public')->put($path, 'logo');
            Storage::disk('local')->put($private, 'private');

            $this->get('/storage/'.$path)->assertOk()->assertStreamedContent('logo');
            $this->get('/storage/'.$private)->assertNotFound();

            // Anonymous uploads must stay rejected, with or without the upload flag.
            $this->call('PUT', '/storage/'.$path, content: 'hacked')->assertForbidden();
            $this->call('PUT', '/storage/'.$path.'?upload=1', content: 'hacked')->assertForbidden();
            $this->assertSame('logo', Storage::disk('public')->get($path));
        } finally {
            Storage::disk('public')->delete($path);
            Storage::disk('local')->delete($private);
        }
    }
}
