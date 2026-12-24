<script>
import DirectoriesApi from './api/storageRequestDirectories.js';
import FilesApi from './api/storageRequestFiles.js';
import StorageRequestApi from './api/storageRequests.js';
import {FileBrowserComponent} from './import.js';
import {handleErrorResponse} from './import.js';
import {Http} from './import.js';
import {LoaderMixin} from './import.js';
import {reactive} from 'vue';
import {sizeForHumans} from './utils.js';

// Number of times a file upload is retried.
const RETRY_UPLOAD = 3;

// Maximum number of files that are uploaded concurrently.
const MAX_CONCURRENT_UPLOADS = 5;

// Maximum combined size (in bytes) of files that are uploaded concurrently. A larger file
// is uploaded on its own.
const MAX_CONCURRENT_UPLOAD_SIZE = 5E+7;

export default {
    mixins: [LoaderMixin],
    components: {
        fileBrowser: FileBrowserComponent,
    },
    data() {
        return {
            activeUploads: [],
            files: [],
            finished: false,
            finishedUploadedSize: 0,
            loadedUnfinishedRequest: false,
            maxSize: -1,
            rootDirectory: {
                name: '',
                directories: {},
                files: [],
                selected: false,
            },
            selectedDirectory: null,
            storageRequest: null,
            availableQuotaBytes: 0,
            maxFilesizeBytes: 0,
            exceedsMaxFilesize: false,
            chunkSize: 0,
            showInvalidCharError: false,
            failedFiles: [],
            nbrDuplicatedFiles: 0,
            ignoreFiles: false,
            allowedMimetypes: [],
            denyCharacterRegex: null,
            omitsFilesOrDirectory: false,
            omitsDuplicateNames: false,
        };
    },
    computed: {
        totalSize() {
            return this.computeTotalSize(this.files);
        },
        totalSizeToUpload() {
            return this.computeTotalSizeUpload(this.files);
        },
        totalSizeToUploadForHumans() {
            return sizeForHumans(this.totalSizeToUpload);
        },
        totalSizeForHumans() {
            return sizeForHumans(this.totalSize);
        },
        totalSizeFailedFiles() {
            return this.computeTotalSize(this.failedFiles);
        },
        totalSizeToUploadFailedFiles() {
            return this.computeTotalSizeUpload(this.failedFiles);
        },
        totalSizeFailedFilesToUploadForHumans() {
            return sizeForHumans(this.totalSizeToUploadFailedFiles);
        },
        totalSizeFailedFilesForHumans() {
            return sizeForHumans(this.totalSizeFailedFiles);
        },
        hasDuplicatedFiles() {
            return this.nbrDuplicatedFiles > 0;
        },
        hasSelectedDirectory() {
            return this.selectedDirectory !== null;
        },
        selectedDirectoryName() {
            return this.selectedDirectory.name;
        },
        hasFiles() {
            return this.files.length > 0;
        },
        uploadedSize() {
            return this.activeUploads.reduce(function (carry, upload) {
                return carry + upload.uploadedSize;
            }, this.finishedUploadedSize);
        },
        uploadedPercent() {
            return Math.round(this.uploadedSize / this.totalSizeToUpload * 100);
        },
        uploadedPercentFailedFiles(){
            return Math.round(this.uploadedSize / this.totalSizeToUploadFailedFiles * 100);
        },
        uploadedSizeForHumans() {
            return sizeForHumans(this.uploadedSize);
        },
        exceedsMaxSize() {
            return this.availableQuotaBytes !== -1 && (this.totalSize + this.usedQuota) > this.availableQuotaBytes;
        },
        canSubmit() {
            return this.hasFiles && !this.exceedsMaxSize;
        },
        availableQuota() {
            return sizeForHumans(this.availableQuotaBytes);
        },
        maxFilesize() {
            return sizeForHumans(this.maxFilesizeBytes);
        },
        hasError() {
            return this.finishIncomplete || this.noFilesUploaded;
        },
        editable(){
            return !this.loading && !this.finished;
        },
        remainingQuota(){
            return sizeForHumans(this.availableQuotaBytes - this.usedQuota);
        },
        finishIncomplete(){
            return this.failedFiles.length > 0;
        },
        noFilesUploaded() {
            let nbrFailedFiles = this.getFailedFiles().length;
            return this.exceedsMaxSize
                || (this.nbrDuplicatedFiles === this.files.length)
                || (nbrFailedFiles === this.files.length)
                || (this.nbrDuplicatedFiles + nbrFailedFiles) === this.files.length;
        },
        allowedMimetypeString() {
            return this.allowedMimetypes.join(',');
        },
    },
    methods: {
        computeTotalSize(files){
            return files.reduce(function (carry, file) {
                return carry + file.size;
            }, 0);
        },
        computeTotalSizeUpload(files){
            return files.reduce(function (carry, file) {
                if (file.saved) {
                    return carry;
                }

                return carry + file.size;
            }, 0);
        },
        handleFilesChosen(event) {
            // Force users to create new directories for their files. Otherwise they
            // could upload all their files in the same directory in multiple storage
            // requests, which should be avoided.
            if (!this.hasSelectedDirectory) {
                return;
            }

            let newFiles = Array.from(event.target.files)
                .filter(file => file.size <= this.maxFilesizeBytes);

            if (newFiles.length < event.target.files.length) {
                this.exceedsMaxFilesize = true;
            }

            newFiles = newFiles.filter(file => this.allowedMimetypes.includes(file.type));

            // Replace spaces by underscores in file name due to error when uploading files >5GB. 
            // Also removes some other characters.
            // See: https://github.com/biigle/user-storage/issues/16.
            let newNames = new Set();
            newFiles = newFiles.reduce((res, file) => {
                let newName = this.removeInvalidCharacters(file.name);
                let shouldRename = file.name !== newName;
                this.showInvalidCharError = this.showInvalidCharError || shouldRename;

                let indexOfExt = newName.lastIndexOf(".");
                let newFileName = newName.substring(0, indexOfExt);
                let newNameIsValid = newFileName.length > 0 && newFileName.replaceAll("_", "").length > 0;
                this.omitsFilesOrDirectory = this.omitsFilesOrDirectory || !newNameIsValid

                // Different files can get the same name if characters are replaced. Only
                // one of them could be stored.
                let isDuplicate = newNames.has(newName);
                this.omitsDuplicateNames = this.omitsDuplicateNames || isDuplicate;

                if (newNameIsValid && !isDuplicate) {
                    newNames.add(newName);
                    res.push(shouldRename ? new File([file], newName, { type: file.type }) : file);
                }
                return res;
            }, []);

            let files = this.selectedDirectory.files;

            // Remove selected files that were already uploaded.
            let savedFileNames = files.filter(f => f.saved).map(f => f.name);
            newFiles = newFiles.filter(file => !savedFileNames.includes(file.name));

            // Remove previously selected files that were not yet uploaded and now
            // selected again. The newer selection should be used and is added below.
            let newFileNames = newFiles.map(f => f.name);
            files = files.filter(f => f.saved || !newFileNames.includes(f.name));

            newFiles.forEach((file) => {
                file._status = reactive({
                    failed: false,
                    info: false,
                });
                files.push(file);
            });

            this.selectedDirectory.files = files;
            this.syncFiles();
        },
        removeInvalidCharacters(path) {
            return path.replace(this.denyCharacterRegex, (c) => (c === ' ' ? '_' : ''));
        },
        getNewDirectory(name) {
            return {
                name: name,
                directories: {},
                files: [],
                selected: false,
            };
        },
        handleNewDirectory(path, root) {
            let newDirectory;
            let directories = this.rootDirectory.directories;
            if (this.hasSelectedDirectory) {
                if (!root) {
                    directories = this.selectedDirectory.directories;
                }
                this.selectedDirectory.selected = false;
            }

            // Windows-style directory separators are converted before.
            this.sanitizePath(path).split('/').forEach((name) => {
                if (!directories.hasOwnProperty(name)) {
                    newDirectory = directories[name] = this.getNewDirectory(name);
                }

                directories = directories[name].directories;
            });

            newDirectory.selected = true;
            this.selectedDirectory = newDirectory;
        },
        addDirectory(root) {
            let name = prompt('Please enter the new directory name');
            if (name) {
                let newName = this.removeInvalidCharacters(name);
                let shouldRename = name !== newName;
                this.showInvalidCharError = this.showInvalidCharError || shouldRename;

                if (newName.length === 0 || newName.replaceAll("_", "").length === 0) {
                    this.omitsFilesOrDirectory = true;
                    return;
                }

                name = shouldRename ? newName : name;
                this.handleNewDirectory(name, root === true);
            }
        },
        addRootDirectory() {
            this.addDirectory(true);
        },
        addFiles() {
            this.$refs.fileInput.click();
        },
        selectDirectory(directory) {
            if (this.hasSelectedDirectory) {
                this.selectedDirectory.selected = false;
            }

            this.selectedDirectory = directory;
            this.selectedDirectory.selected = true;
        },
        unselectDirectory() {
            if (this.hasSelectedDirectory) {
                this.selectedDirectory.selected = false;
                this.selectedDirectory = null;
            }
        },
        removeDirectory(directory, path) {
            // Remove the leading slash from the path.
            path = path.slice(1);
            let directories = this.rootDirectory.directories;
            let breadcrumbs = path.split('/').slice(0, -1);
            breadcrumbs.forEach(function (name) {
                directories = directories[name].directories;
            });

            let promise;
            // Handle case where the directory was previously uploaded and should
            // actually be deleted.
            let hasSavedFiles = directories[directory.name].files.reduce(function (c, f) {
                return c || f.saved === true;
            }, false);
            if (hasSavedFiles) {
                promise = DirectoriesApi.delete({id: this.storageRequest.id}, {directories: [path]});
            } else {
                promise = Promise.resolve();
            }

            promise.then(() => {
                delete directories[directory.name];
                if (this.hasSelectedSubdirectory(directory)) {
                    this.selectedDirectory = null;
                }

                this.syncFiles();
            }, handleErrorResponse);
        },
        hasSelectedSubdirectory(directory) {
            return Object.keys(directory.directories).reduce((carry, key) => {
                return carry || this.hasSelectedSubdirectory(directory.directories[key]);
            }, directory.selected);
        },
        removeFile(file, path) {
            // Remove the leading slash from the path.
            path = path.slice(1);
            let directory = this.rootDirectory;
            let breadcrumbs = path.split('/');
            breadcrumbs.forEach(function (name) {
                directory = directory.directories[name];
            });
            let files = directory.files;
            // Handle case where the file was previously uploaded and should actually be
            // deleted.
            let promise;
            if (file.saved) {
                promise = FilesApi.delete({id: file.id});
            } else {
                promise = Promise.resolve();
            }

            promise.then(() => {
                let index = files.indexOf(file);
                if (index !== -1) {
                    files.splice(index, 1);
                }

                this.syncFiles();
            }, handleErrorResponse);
        },
        extractFiles(directory, prefix) {
            prefix = prefix ? `${prefix}/${directory.name}` : directory.name;

            let files = [];
            for (let key in directory.directories) {
                files = files.concat(this.extractFiles(directory.directories[key], prefix))
            }

            return files.concat(directory.files.map(function (file) {
                return {
                    prefix: prefix,
                    size: file.size,
                    file: file,
                    directory: directory,
                };
            }));
        },
        syncFiles() {
            this.files = this.extractFiles(this.rootDirectory);
        },
        handleSubmit(reupload = false) {
            if (!this.canSubmit) {
                return;
            }
            let hasError = false;

            this.startLoading();

            // Don't use failedFiles because files may have been removed in the meantime.
            let files = reupload ? this.getFailedFiles() : this.files;

            this.uploadAllFiles(files)
                .then(this.maybeFinishSubmission)
                .catch((e) => {
                    handleErrorResponse(e);
                    hasError = true;
                    this.markUnsavedFilesAsFailed();
                })
                .finally(() => {
                    this.finishLoading();
                    this.resetSizes();
                    // Must be set here, otherwise array is read and written simulteneously
                    this.failedFiles = this.getFailedFiles();
                    this.finished = !this.finishIncomplete && !hasError;
                });
        },
        getFailedFiles() {
            return this.files.filter(f => f.file._status.failed);
        },
        markUnsavedFilesAsFailed() {
            // If there are failed files, only these can be retried or ignored before the
            // storage request is submitted. Include all other files that were not
            // uploaded because of an error, as they would be silently skipped otherwise.
            if (this.getFailedFiles().length > 0) {
                this.files.filter(f => !f.file.saved)
                    .forEach(f => f.file._status.failed = true);
            }
        },
        async uploadAllFiles(files) {
            // Exclude files initialized from an unfinished request.
            let queue = files.filter(f => f.file.saved !== true);
            let promises = new Set();
            let errors = [];

            // Stop on the first error but wait for the active uploads to finish below.
            while (queue.length > 0 && errors.length === 0) {
                if (!this.canStartUpload(queue[0])) {
                    await Promise.race(promises);
                    continue;
                }

                // This can also be reset to null by a failed chunked upload.
                if (this.storageRequest === null) {
                    let response = await StorageRequestApi.save();
                    this.storageRequest = response.body;
                }

                let promise = this.uploadFile(queue.shift())
                    .catch((e) => errors.push(e))
                    .finally(() => promises.delete(promise));
                promises.add(promise);
            }

            await Promise.all(promises);

            if (errors.length > 0) {
                throw errors[0];
            }
        },
        canStartUpload(file) {
            if (this.activeUploads.length === 0) {
                return true;
            }

            // Chunked files are always uploaded on their own because the whole storage
            // request may be deleted if a chunk fails.
            if (this.isChunked(file) || this.activeUploads.some(u => u.chunked)) {
                return false;
            }

            let activeSize = this.computeTotalSize(this.activeUploads);

            return this.activeUploads.length < MAX_CONCURRENT_UPLOADS
                && activeSize + file.file.size <= MAX_CONCURRENT_UPLOAD_SIZE;
        },
        isChunked(file) {
            return file.file.size > this.chunkSize;
        },
        resetSizes(){
            this.activeUploads = [];
            this.finishedUploadedSize = 0;
        },
        uploadFile(file) {
            let upload = reactive({
                size: file.file.size,
                chunked: this.isChunked(file),
                uploadedSize: 0,
            });
            this.activeUploads.push(upload);

            let updateUploadedSize = (size) => {
                upload.uploadedSize = size;
            };

            let updateFinishedSize = () => {
                this.finishedUploadedSize += file.file.size;
            };

            let removeUpload = () => {
                this.activeUploads = this.activeUploads.filter(u => u !== upload);
            };

            let handleFailedFile = (e) => {
                // Do not add duplicated files to failed files,
                // because they cannot be uploaded.
                if (e.body?.errors?.['file_duplicated']) {
                    file.file.saved = true;
                    file.file._status.info = true;
                    this.nbrDuplicatedFiles += 1;
                    // Set status of failed files on false, because they will not be saved
                    // and will otherwise block the upload
                    if (file.file._status.failed) {
                        file.file._status.failed = false;
                    }
                    return;
                }

                // Also catch the chunk index error,
                // as it is caused by the race between the save and delete requests.
                if (e.status === 500 || e.body?.errors?.['chunk_index']) {
                    file.file.saved = false;
                    file.file._status.failed = true;
                    return;
                }

                throw e;
            };

            let promise;
            if (upload.chunked) {
                promise = this.uploadChunkedFile(file, updateUploadedSize)
                    .then(() => {
                        if (file.file._status.failed) {
                            file.file._status.failed = false;
                        }
                    }, handleFailedFile);
            } else {
                promise = this.uploadBlob(file.file, file.prefix, updateUploadedSize)
                    .then(function (response) {
                        // Set saved to handle these files and directories differently when
                        // they should be deleted.
                        file.file.saved = true;
                        file.file.id = response.body.id;

                        if (file.file._status.failed) {
                            file.file._status.failed = false;
                        }
                    }, handleFailedFile);
            }

            return promise
                .then(updateFinishedSize)
                .finally(removeUpload);
        },
        uploadChunkedFile(file, onProgress) {
            let prefix = file.prefix;
            file = file.file;

            let start = 0;
            let chunkIndex = 0;
            let totalChunks = Math.ceil(file.size / this.chunkSize);
            let uploadNextChunk = (loop) => {
                if (start === file.size) {
                    return Promise.resolve();
                }

                let end = Math.min(start + this.chunkSize, file.size);
                let chunk = new File([file.slice(start, end)], file.name, {
                    type: file.type,
                    lastModified: file.lastModified,
                });
                let retryCount = 0;
                let retryChunk = file._status.failed ? 1 : 0;
                let finishedChunksSize = start;
                let onChunkProgress = (size) => onProgress(finishedChunksSize + size);

                let promise = this.uploadBlob(chunk, prefix, onChunkProgress, chunkIndex, totalChunks, retryCount, retryChunk);
                start = end;
                chunkIndex += 1;

                promise = promise.catch((e) => {
                    // Delete the whole file if any chunk upload fails. The file is
                    // retried again next time. There is no easy way to resume a
                    // chunked file that partly failed during upload.
                    if (file.id !== undefined) {
                        if (this.files.filter(f => f.file.saved).length > 1) {
                            FilesApi.delete({id: file.id}).catch((e) => {
                                if (e.status !== 404) {
                                    throw e;
                                }
                                // Do nothing if file already has been deleted.
                            });
                        } else {
                            // If this is the only saved file, we must delete the
                            // whole storage request.
                            StorageRequestApi.delete({id: this.storageRequest.id}).catch((e) => {
                                if (e.status !== 404) {
                                    throw e;
                                }
                                // Do nothing if file already has been deleted.
                            });
                            this.storageRequest = null;
                        }
                        delete file.id;
                        file.saved = false;
                    }

                    throw e;

                });

                if (loop) {
                    return promise.then(uploadNextChunk);
                }

                return promise;
            }

            return uploadNextChunk()
                .then(function (response) {
                    // Set saved to handle these files and directories differently when
                    // they should be deleted.
                    file.saved = true;
                    file.id = response.body.id;
                })
                .then(() => uploadNextChunk(true));
        },
        uploadBlob(blob, prefix, onProgress, chunkIndex, totalChunks, retryCount, retryChunk = 0) {
            retryCount = retryCount || 1;

            let data = new FormData();
            data.append('file', blob);
            data.append('prefix', prefix);
            data.append('retry', retryChunk);

            if (chunkIndex !== undefined && totalChunks !== undefined) {
                data.append('chunk_index', chunkIndex);
                data.append('chunk_total', totalChunks);
            }

            let url = `api/v1/storage-requests/${this.storageRequest.id}/files`;

            // Don't use the API resource object because it does not allow tracking of
            // the upload progress.
            return Http.post(url, data, {
                    uploadProgress: (event) => {
                        if (event.lengthComputable) {
                            onProgress(event.loaded);
                        }
                    },
                })
                .catch((e) => {
                    // Try uploading again on server error until number of retries is
                    // reached.
                    if (e.status >= 500 && retryCount < RETRY_UPLOAD) {
                        // Add delay to prevent failing uploads due to e.g. BIIGLE instance updates or
                        // short moments of unavailability.
                        retryChunk = 1;
                        return new Promise((resolve) => {
                            setTimeout(() => resolve(this.uploadBlob(blob, prefix, onProgress, chunkIndex, totalChunks, retryCount + 1, retryChunk)), 5000);
                        });
                    }
                    throw e;
                });
        },
        maybeFinishSubmission() {
            if (!this.ignoreFiles && (this.files.filter(f => f.file._status.failed).length > 0) || this.noFilesUploaded) {
                return Promise.resolve();
            }

            return StorageRequestApi.update({ id: this.storageRequest.id }, {})
                .then(() => {
                    this.ignoreFiles = false;
                });
        },
        skipFailedFiles() {
            this.ignoreFiles = true;
            this.failedFiles = [];
            this.maybeFinishSubmission()
                .catch(handleErrorResponse);
        },
        addExistingFiles(files) {
            files.forEach(this.addExistingFile);
            this.syncFiles();
        },
        addExistingFile(file) {
            let path = file.path;
            let breadcrumbs = path.split('/');
            let filename = breadcrumbs.pop();
            let currentDirectory = this.rootDirectory;
            breadcrumbs.forEach((dirname) => {
                if (!currentDirectory.directories.hasOwnProperty(dirname)) {
                    currentDirectory.directories[dirname] = this.getNewDirectory(dirname);
                }
                currentDirectory = currentDirectory.directories[dirname];
            });

            currentDirectory.files.push({
                saved: true,
                name: filename,
                size: file.size,
                id: file.id,
            });
        },
        sanitizePath(path) {
            // Scnchronize this with Rules/FilePrefix.php.

            // Convert Windows directory separators to Unix.
            path = path.replace(/\\/g, '/');

            // Remove all characters that we don't want to see in a directory name
            // (except "/"" directory separators that are removed later).
            // \p{Letter} is a unicode property escape, see:
            // https://developer.mozilla.org/en-US/docs/Web/JavaScript/Guide/Regular_Expressions/Unicode_Property_Escapes
            path = path.replace(/[^\p{L}\p{N}\-_ /.()[\]]/ug, '');

            // Trim unwanted characters
            path = path.replace(/^[^\p{L}\p{N}]/ug, '');
            path = path.replace(/[^\p{L}\p{N})\]]$/ug, '');

            // Remove double slashes.
            path = path.replace(/\/+/g, '/');

            return path;
        },
        reinitializeFiles() {
            this.files.map(f => {
                f.file._status = reactive({
                    failed: false,
                    info: false,
                });
            });
        },
    },
    created() {
        this.availableQuotaBytes = biigle.$require('user-storage.availableQuota');
        this.maxFilesizeBytes = biigle.$require('user-storage.maxFilesize');
        this.chunkSize = biigle.$require('user-storage.chunkSize');
        this.usedQuota = biigle.$require('user-storage.usedQuota');
        this.allowedMimetypes = biigle.$require('user-storage.allowedMimetypes');
        const denyCharacters = biigle.$require('user-storage.denyCharacters');
        this.denyCharacterRegex = new RegExp(`[${denyCharacters.join('')}]`, 'gu');
        // This remains null if no previous request exists.
        this.storageRequest = biigle.$require('user-storage.previousRequest');
        if (this.storageRequest && this.storageRequest.files.length > 0) {
            this.addExistingFiles(this.storageRequest.files);
            this.loadedUnfinishedRequest = true;
        }

        window.addEventListener('beforeunload', (e) => {
            if (this.loading) {
                e.preventDefault();
                e.returnValue = '';

                return 'This page is asking you to confirm that you want to leave - the file upload is still in progress.';
            }
        });

        if (this.files.length !== 0) {
            // Reinitialize file status
            this.reinitializeFiles();
        }
    },
};
</script>
