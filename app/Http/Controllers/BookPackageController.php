<?php

namespace App\Http\Controllers;

use App\Actions\Backup\BookPackageRejected;
use App\Actions\Backup\CreateBookPackage;
use App\Actions\Backup\ImportBookPackage;
use App\Actions\LogSecurityEvent;
use App\Models\Book;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class BookPackageController extends Controller
{
    public function __construct(private LogSecurityEvent $logSecurityEvent) {}

    public function export(Request $request, Book $book, CreateBookPackage $create): BinaryFileResponse|RedirectResponse
    {
        abort_unless($book->user_id === $request->user()->id, 403);

        $temporary = tempnam(sys_get_temp_dir(), 'inkrail-package-') ?: throw new RuntimeException('Could not create a temporary file.');

        try {
            $create($book, $temporary);
        } catch (Throwable $exception) {
            @unlink($temporary);
            if (! $exception instanceof BookPackageRejected) {
                report($exception);
            }
            $this->logSecurityEvent->failure('books.package_export_failed', $book);
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception instanceof BookPackageRejected ? $exception->getMessage() : __('The book package could not be created.')]);

            return to_route('books.show', $book);
        }

        ($this->logSecurityEvent)('books.package_exported', $book);

        return response()->download($temporary, 'inkrail-book-'.$book->slug.'-'.now()->format('Ymd-His').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    public function import(Request $request, ImportBookPackage $import): RedirectResponse
    {
        $data = $request->validate([
            'package' => ['required', 'file', 'extensions:zip', 'max:102400'],
        ]);

        try {
            $book = $import($data['package']->getRealPath(), $request->user());
        } catch (BookPackageRejected $exception) {
            $this->logSecurityEvent->failure('books.package_import_rejected', $request->user());

            throw ValidationException::withMessages(['package' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            if (! $exception instanceof RuntimeException) {
                report($exception);
            }
            $this->logSecurityEvent->failure('books.package_import_rejected', $request->user());

            throw ValidationException::withMessages(['package' => __('The book package could not be imported.')]);
        }

        ($this->logSecurityEvent)('books.package_imported', $book);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Book imported.')]);

        return to_route('books.show', $book);
    }
}
