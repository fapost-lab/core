import { sendUpload, type FileUploader } from '@shared/forms/upload'

/** The uploader of a hosted form: the link's token travels in the body with the field, never in the URL. */
export function hostedUploader(uploadUrl: string, token: string): FileUploader {
    return (fieldId, file, onProgress) => sendUpload(uploadUrl, {}, { token, field: fieldId }, file, onProgress)
}
