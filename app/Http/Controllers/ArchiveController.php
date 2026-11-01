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

    /**
     * @OA\Get(
     *      path="/api/archive",
     *      operationId="index archive",
     *      tags={"Archive"},
     *      summary="Archived (closed / deleted) items",
     *      description="Filters: type (string or array), reason (deleted|closed), source (web|app), q, from, to, page, per_page",
     *      @OA\Response(response=200, description="הפעולה התבצעה בהצלחה"),
     *      @OA\Response(response=500, description="אירעה שגיאה")
     * )
     */
    public function index(Request $request)
    {
        $result = $this->ArchiveService->getItems($request->only(['type', 'reason', 'source', 'q', 'from', 'to', 'per_page', 'page']));
        if ($result instanceof HttpStatusEnum) {
            return response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION] + $result, Response::HTTP_OK);
    }

    /**
     * @OA\Get(path="/api/archive/{uuid}", operationId="show archive item", tags={"Archive"}, summary="One archived item",
     *      @OA\Response(response=200, description="הפעולה התבצעה בהצלחה"),
     *      @OA\Response(response=404, description="הפריט לא נמצא בארכיון"))
     */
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

    /**
     * @OA\Post(path="/api/archive/import", operationId="import archive", tags={"Archive"},
     *      summary="Monthly import from the mobile app: without a file, imports the tasks JSON and attachments waiting in the bucket (import-jsons, import-files); with a file (multipart, field: file), imports that export",
     *      @OA\Response(response=200, description="הפעולה התבצעה בהצלחה"),
     *      @OA\Response(response=404, description="לא נמצא קובץ JSON לייבוא משימות בתיקיית import-jsons"),
     *      @OA\Response(response=422, description="קובץ הייבוא אינו תקין"))
     */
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

    /**
     * @OA\Post(path="/api/archive/ftp", operationId="import archive from ftp", tags={"Archive"},
     *      summary="Pulls the tasks JSON, images and PDFs waiting on the FTP server into the bucket and imports them; only files named PrtlHatal_<uuid>_<day>_<H>_<M>_<S>.json (the tasks JSON) or PrtlHatalFiles_<uuid>_<day>_<H>_<M>_<S>.<extension> (images and PDFs) are read (any other file on the server is left alone), each one once; a backup is kept in loaded-jsons / loaded-files",
     *      @OA\Response(response=200, description="הפעולה התבצעה בהצלחה"),
     *      @OA\Response(response=404, description="לא נמצאו קבצים לייבוא בשרת ה-FTP"),
     *      @OA\Response(response=503, description="החיבור לשרת ה-FTP לא הוגדר"))
     */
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

    /**
     * @OA\Post(path="/api/archive/files", operationId="import archive files", tags={"Archive"},
     *      summary="Monthly import of the tasks' chat files (multipart, files[]: images, documents or ZIP archives). Files named <file uuid>.<extension> are linked to their task",
     *      @OA\Response(response=200, description="הפעולה התבצעה בהצלחה"),
     *      @OA\Response(response=422, description="סוג הקובץ אינו נתמך"))
     */
    public function importFiles(ImportArchiveFilesRequest $request, ArchiveFileService $files)
    {
        $result = $files->import($request->file('files', []));
        if ($result instanceof HttpStatusEnum) {
            return response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION, 'data' => $result], Response::HTTP_OK);
    }
}
