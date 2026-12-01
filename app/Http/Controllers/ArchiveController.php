<?php

namespace App\Http\Controllers;

use App\Enums\HttpStatusEnum;
use App\Enums\ResponseMessages;
use App\Http\Requests\ImportArchiveFilesRequest;
use App\Http\Requests\ImportArchiveRequest;
use App\Services\ArchiveFileService;
use App\Services\ArchiveService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ArchiveController extends Controller
{
    public function __construct(private ArchiveService $ArchiveService) {}

    /** Archived items, filtered by type, reason, source, text, dates and page. */
    public function index(Request $request)
    {
        $result = $this->ArchiveService->getItems($request->only(['type', 'reason', 'source', 'q', 'from', 'to', 'per_page', 'page']));
        if ($result instanceof HttpStatusEnum) {
            return response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION] + $result, Response::HTTP_OK);
    }

    /** One archived item. */
    public function show(string $uuid)
    {
        $result = $this->ArchiveService->getItem($uuid);
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::NOT_FOUND => response()->json(['message' => ResponseMessages::ARCHIVE_ITEM_NOT_FOUND], Response::HTTP_NOT_FOUND),
                default => response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION, 'data' => $result], Response::HTTP_OK);
    }

    /** Imports the exports waiting in the bucket, or an uploaded tasks / tickets JSON. */
    public function import(ImportArchiveRequest $request)
    {
        $result = $this->ArchiveService->import($request->file('file'));
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::NOT_FOUND => response()->json(['message' => ResponseMessages::TASK_IMPORT_FILE_NOT_FOUND], Response::HTTP_NOT_FOUND),
                HttpStatusEnum::INVALID => response()->json(['message' => ResponseMessages::ARCHIVE_IMPORT_INVALID], Response::HTTP_UNPROCESSABLE_ENTITY),
                default => response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION, 'data' => $result], Response::HTTP_OK);
    }

    /** Pulls the exports and chat files waiting on the FTP server, then imports them. */
    public function importFtp()
    {
        $result = $this->ArchiveService->importFromFtp();
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::NOT_FOUND => response()->json(['message' => ResponseMessages::FTP_IMPORT_FILE_NOT_FOUND], Response::HTTP_NOT_FOUND),
                HttpStatusEnum::MISSING => response()->json(['message' => ResponseMessages::FTP_NOT_CONFIGURED], Response::HTTP_SERVICE_UNAVAILABLE),
                default => response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION, 'data' => $result], Response::HTTP_OK);
    }

    /** Imports chat files: images, documents, voice recordings or ZIP archives. */
    public function importFiles(ImportArchiveFilesRequest $request, ArchiveFileService $files)
    {
        $result = $files->import($request->file('files', []));
        if ($result instanceof HttpStatusEnum) {
            return response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION, 'data' => $result], Response::HTTP_OK);
    }
}
