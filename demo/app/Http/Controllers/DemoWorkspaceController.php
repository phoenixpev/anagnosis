<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

class DemoWorkspaceController extends Controller
{
    public function quickScan(): Response
    {
        return Inertia::render('QuickScan');
    }

    public function vault(): Response
    {
        return Inertia::render('Vault');
    }

    public function importer(): Response
    {
        return Inertia::render('Importer');
    }

    public function records(): Response
    {
        return Inertia::render('Records');
    }

    public function batch(): Response
    {
        return Inertia::render('Batch');
    }

    public function playground(): Response
    {
        return Inertia::render('Playground');
    }

    public function auditLogs(): Response
    {
        return Inertia::render('AuditLogs');
    }
}
