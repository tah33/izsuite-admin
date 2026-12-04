<?php

namespace App\Http\Requests\Api\Files;

use App\Enums\FileCollection;

/** A customer subscription's attachments (Doc 20 section 20.9 - Phase B2): a signed order form, the customer's terms - documents and pictures. */
class UploadSubscriptionAttachmentsRequest extends UploadFilesRequest
{
    public function collection(): FileCollection
    {
        return FileCollection::Attachments;
    }

    protected function typesMessage(): string
    {
        return 'Attach PDFs, pictures, Word, Excel or PowerPoint files, CSV or text files, or ZIP archives.';
    }
}
