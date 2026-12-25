<?php

namespace Tests\Feature\Foundation;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Il layout del pannello mostra già i messaggi di esito: una pagina che li ripete li fa leggere due volte. */
class MessaggiUnaVoltaTest extends TestCase
{
    public function test_nessuna_pagina_del_pannello_ripete_i_messaggi_del_layout(): void
    {
        $this->assertStringContainsString("@include('partials.flash')", File::get(resource_path('views/layouts/app.blade.php')));

        $doppie = collect(File::allFiles(resource_path('views')))
            ->filter(fn ($file) => str_contains($file->getContents(), "@extends('layouts.app')")
                && Str::isMatch("/partials\\.flash|\\{\\{ session\\('(success|message|warning|error|danger)'\\) \\}\\}/", $file->getContents()))
            ->map(fn ($file) => $file->getRelativePathname())->values()->all();

        $this->assertSame([], $doppie);
    }
}
