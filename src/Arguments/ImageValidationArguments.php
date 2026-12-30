<?php

namespace LegitHealth\MedicalDevice\Arguments;

use InvalidArgumentException;

readonly class ImageValidationArguments implements MedicalDeviceArguments
{
    /**
     * @param string[] $medias the images in base64
     * @param string|null $contentType the MIME type of every image, sent as `contentAttachment.contentType`; null sends
     *                                 none. DICOM files need `MedicalDeviceArguments::CONTENT_TYPE_DICOM`.
     */
    public function __construct(
        public array $medias,
        public ?string $contentType = null
    ) {
        if (\count($medias) === 0 || \count($medias) > 5) {
            throw new InvalidArgumentException('The medias array must contain between 1 and 5 images');
        }
    }

    public function jsonSerialize(): mixed
    {
        return [
            "payload" => array_map(fn($attachment) => [
                "contentAttachment" => $this->contentType === null
                    ? ["data" => $attachment]
                    : ["contentType" => $this->contentType, "data" => $attachment]
            ], $this->medias)
        ];
    }
}
