<?php

namespace Biigle\Modules\UserStorage\Http\Controllers\Api;

use Biigle\Http\Controllers\Api\Controller;
use Biigle\Modules\UserStorage\Http\Requests\DestroyStorageRequestFile;
use Biigle\Modules\UserStorage\Http\Requests\StoreStorageRequestFile;
use Biigle\Modules\UserStorage\Jobs\DeleteStorageRequestFile;
use Biigle\Modules\UserStorage\StorageRequest;
use Biigle\Modules\UserStorage\StorageRequestFile;
use Biigle\Modules\UserStorage\User;
use DB;
use Exception;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use RuntimeException;
use Storage;

class StorageRequestFileController extends Controller
{
    /**
     * Times to attempt storing a new file.
     *
     * @var int
     */
    const STORE_ATTEMPTS = 2;

    /**
     * Store a file for a new storage request.
     *
     * @api {post} storage-requests/:id/files Upload a file for a storage request
     * @apiGroup UserStorage
     * @apiName StoreStorageRequestFile
     * @apiPermission storageRequestOwner
     *
     * @apiParam {Number} id The storage request ID.
     *
     * @apiParam (Required arguments) {File} file The file to add to the storage request.
     *
     * @apiParam (Optional arguments) {string} prefix Optional prefix to prepend to the filename. Use slashes to create directories.
     * @apiParam (Optional arguments) {int} chunk_index Index of the uploaded chunk in case the file is uploaded in chunks. The first chunk must be uploaded first.
     * @apiParam (Optional arguments) {int} chunk_total Total number of chunks for this file in case the file is uploaded in chunks.
     * @apiParam (Optional arguments) {bool} retry Bool is used to change the retry count if a chunked file failed previously and should be saved now.
     * 
     * @param StoreStorageRequestFile $request
     *
     * @return \Illuminate\Http\Response
     */
    public function store(StoreStorageRequestFile $request)
    {
        // Retry the whole transaction a few times:
        // - We observed storage backends that threw random errors which did not
        //   happen again after a retry.
        // - A unique constraint violation means that a concurrent request for the
        //   same file (e.g. a client retry after a proxy timeout) committed first.
        //   The next attempt finds the stored file and only increments the retry
        //   count.
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn () => $this->storeFile($request));
            } catch (UniqueConstraintViolationException | UnableToWriteFile $e) {
                if ($attempt >= self::STORE_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Store a file for a new storage request. Must be called inside a transaction.
     *
     * @param StoreStorageRequestFile $request
     *
     * @return StorageRequestFile
     */
    protected function storeFile(StoreStorageRequestFile $request)
    {
        $sr = $request->storageRequest;

        $file = $request->file('file');
        $disk = config('user_storage.pending_disk');
        $filePath = $request->getFilePath();

        // Lock the file model until the transaction is committed so concurrent
        // requests for the same file (e.g. client retries after a proxy timeout)
        // are processed sequentially. Otherwise they could add the same chunk
        // twice or overwrite each other's received chunks.
        $fileModel = $request->getStorageRequestFile(lock: true);

        if ($request->chunkOrFileExists($fileModel)) {
            // Use retry counts to determine if a delete request still should be executed.
            // A delete request can be outdated if in the mean time a save request was
            // sent for the same file. Then the retry count is changed.
            $fileModel->increment('retry_count');

            return $fileModel;
        }

        if ($request->isChunked()) {
            $chunkIndex = (int) $request->input('chunk_index');

            if ($fileModel) {
                $fileModel->update([
                    'size' => $fileModel->size + $file->getSize(),
                    'received_chunks' => array_merge($fileModel->received_chunks, [$chunkIndex]),
                ]);
            } elseif ($chunkIndex === 0) {
                $fileModel = $sr->files()->create([
                    'path' => $filePath,
                    'size' => $file->getSize(),
                    'received_chunks' => [0],
                    'total_chunks' => $request->input('chunk_total'),
                    'retry_count' => 1,
                ]);
            } else {
                // This should never be allowed by the validation.
                throw new Exception('The first chunk must be uploaded first.');
            }

            $filePath .= '.'.$chunkIndex;
        } else {
            $fileModel = $sr->files()->create([
                'path' => $filePath,
                'size' => $file->getSize(),
            ]);
        }

        $success = $file->storeAs($sr->getPendingPath(), $filePath, [
            'disk' => $disk,
            'contentType' => $file->getMimeType(),
        ]);

        if ($success === false) {
            throw UnableToWriteFile::atLocation($filePath);
        }

        return $fileModel;
    }

    /**
     * Show a file of a storage request.
     *
     * @api {get} storage-request-files/:id Show a file
     * @apiGroup UserStorage
     * @apiName ShowStorageRequestFile
     * @apiPermission admin
     *
     * @apiParam {Number} id The storage request file ID
     *
     * @param Request $request
     * @param int $id
     *
     * @return \Illuminate\Http\Response
     */
    public function show(Request $request, $id)
    {
        if (!$request->user()->can('review')) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $file = StorageRequestFile::with('request')->findOrFail($id);

        if (is_null($file->request->expires_at)) {
                $disk = Storage::disk(config('user_storage.pending_disk'));
                $path = $file->request->getPendingPath($file->path);
            } else {
                $disk = Storage::disk(config('user_storage.storage_disk'));
                $path = $file->request->getStoragePath($file->path);
            }

        try {
            $url = $disk->temporaryUrl($path, now()->addDay());

            return redirect($url);
        } catch (RuntimeException $e) {
            // Temporary URLs not supported.
            // Continue with code below.
        }

        try {
            $filename = basename($path);

            return $disk->download($path, $filename, [
                'Content-Disposition' => "inline; filename=\"{$filename}\"",
            ]);
        } catch (UnableToRetrieveMetadata | UnableToReadFile $e) {
            abort(Response::HTTP_NOT_FOUND);
        }
    }

    /**
     * Delete files of a storage request
     *
     * @api {delete} storage-request-files/:id Delete files
     * @apiGroup UserStorage
     * @apiName DestroyStorageRequestFile
     * @apiPermission storageRequestOwner
     *
     * @apiParam {Number} id The storage request file ID.
     *
     * @param DestroyStorageRequestFile $request
     * @return \Illuminate\Http\Response
     */
    public function destroy(DestroyStorageRequestFile $request)
    {
        DeleteStorageRequestFile::dispatch($request->file);
    }
}
