import { useTelegram } from '@tma/composables/useTelegram'
import { sendUpload, type FileUploader } from '@shared/forms/upload'

/** The uploader of a form in the Mini App: signed in by the init data header, like every request of the app. */
export function tmaUploader(formId: string, token: string): FileUploader {
    return (fieldId, file, onProgress) => {
        const { initData } = useTelegram()

        return sendUpload(
            `/tma/api/forms/${encodeURIComponent(formId)}/upload`,
            { 'X-Telegram-Init-Data': initData },
            { token, field: fieldId },
            file,
            onProgress,
        )
    }
}
