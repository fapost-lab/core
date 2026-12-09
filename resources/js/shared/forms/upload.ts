/**
 * Sending one file of a file field to the server before the form is submitted. The server answers `201` with a handle
 * the answer then holds; a refusal it can tell the contact about comes as a message in the contact's language.
 */

/** What the server keeps of an uploaded file (`FormUploadResponse`); `size` is in bytes. */
export interface UploadedFile {
    handle: string
    name: string
    size: number
    mime: string
}

/** `ok: false` carries the server's message for the contact, or null when it gave none (a lost connection, a refused link). */
export type UploadOutcome = { ok: true; file: UploadedFile } | { ok: false; message: string | null }

/** Uploads one file of the field `fieldId`; `onProgress` gets the fraction sent, 0 to 1. Never rejects. */
export type FileUploader = (fieldId: string, file: File, onProgress: (fraction: number) => void) => Promise<UploadOutcome>

/** The first message of a `422` body: `{status: 'invalid', errors: {file: [message]}}` or Laravel's `{message, errors}`. */
export function uploadRefusalMessage(body: unknown): string | null {
    if (typeof body !== 'object' || body === null) {
        return null
    }

    const { errors, message } = body as { errors?: Record<string, unknown>; message?: unknown }

    for (const messages of Object.values(errors ?? {})) {
        if (Array.isArray(messages) && typeof messages[0] === 'string') {
            return messages[0]
        }
    }

    return typeof message === 'string' && message !== '' ? message : null
}

/**
 * A multipart `POST` of `fields` and the `file`, over XMLHttpRequest because only it reports how much of the body has
 * been sent. No cookie travels: the link's token (a field) and, in the Mini App, the init data header are the credentials.
 */
export function sendUpload(
    url: string,
    headers: Record<string, string>,
    fields: Record<string, string>,
    file: File,
    onProgress: (fraction: number) => void,
): Promise<UploadOutcome> {
    return new Promise((resolve) => {
        const request = new XMLHttpRequest()
        const body = new FormData()

        for (const [name, value] of Object.entries(fields)) {
            body.append(name, value)
        }

        body.append('file', file)

        request.open('POST', url)
        request.withCredentials = false
        request.setRequestHeader('Accept', 'application/json')

        for (const [name, value] of Object.entries(headers)) {
            request.setRequestHeader(name, value)
        }

        request.upload.onprogress = (event: ProgressEvent): void => {
            if (event.lengthComputable && event.total > 0) {
                onProgress(Math.min(1, event.loaded / event.total))
            }
        }
        request.onerror = (): void => resolve({ ok: false, message: null })
        request.onabort = (): void => resolve({ ok: false, message: null })
        request.onload = (): void => {
            let parsed: unknown = null

            try {
                parsed = JSON.parse(request.responseText)
            } catch {
                // An answer that is not JSON is a failure the contact can only retry.
            }

            if (request.status === 201 && typeof parsed === 'object' && parsed !== null && typeof (parsed as UploadedFile).handle === 'string') {
                onProgress(1)
                resolve({ ok: true, file: parsed as UploadedFile })

                return
            }

            resolve({ ok: false, message: request.status === 422 ? uploadRefusalMessage(parsed) : null })
        }

        request.send(body)
    })
}
