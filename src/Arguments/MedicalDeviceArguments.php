<?php

namespace LegitHealth\MedicalDevice\Arguments;

use JsonSerializable;

interface MedicalDeviceArguments extends JsonSerializable
{
    public const string CONTENT_TYPE_DICOM = 'application/dicom';
}
