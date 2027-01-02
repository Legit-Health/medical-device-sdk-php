# PHP SDK for Integrating with Legit.Health's Medical Device API

Official SDK for integrating with Legit.Health's Medical Device API 🩺🤖

## Before You Start

Ensure that you have a registered username and password for our API before making any requests.

## Instructions

To start sending requests to Legit.Health's Dermatology API, create an instance of the `LegitHealth\MedicalDevice\MedicalDeviceClient` class. There are several ways to instantiate this object, but the simplest is by using the `createWithBaseUri` method. This static method accepts a single argument: the API's base URL, which varies depending on the environment you're working in. For development purposes, use `https://medical-device-pre.legit.health`.

The `MedicalDeviceClient` class provides four main methods:

- `login`: Requires your username and password, returning an access token that must be included in subsequent requests.
  
- `diagnosisSupport`: Sends a diagnosis support request to the API. Use this method to analyze a set of images to determine the probability of detected pathologies, or to retrieve metrics such as malignancy or the need for referral.

- `imageValidation`: Checks only whether a set of images is valid (quality, dermatological domain and modality), without running the diagnosis. It is much faster than `diagnosisSupport`.

- `severityAssessment`: Sends a severity assessment request to evaluate the severity of a known condition. For example, you can use this method to assess the severity of a psoriasis lesion and calculate the corresponding `APASI` score

## Login Request

Before invoking the diagnosis support or severity assessment methods, you need to obtain an access token. This is done by calling the `login` method of the `MedicalDeviceClient` class. This method expects a username and a password and returns an `AccessToken` object. This object contains the access token and its expiration time in minutes.

```php
$medicalDeviceClient = MedicalDeviceClient::createWithBaseUri('url');
$accessToken = $medicalDeviceClient->login('username', 'password');
$bearerToken = new BearerToken($accessToken->value);
```

## Diagnosis Support Request

The `diagnosisSupport` method of the `MedicalDeviceClient` class accepts three arguments:

- An object of the `DiagnosisSupportArguments` class, containing the images to analyze. **Important**: The maximum allowed length for the `medias` argument is 3.
- A bearer token obtained by invoking the `login` method.
- An object containing request options such as `timeout`.

```php
$fileToUpload1 = $this->currentDir . '/tests/resources/psoriasis_01.png';
$image1 = file_get_contents($fileToUpload1);
$fileToUpload2 = $this->currentDir . '/tests/resources/psoriasis_02.png';
$image2 = file_get_contents($fileToUpload2);
$fileToUpload3 = $this->currentDir . '/tests/resources/psoriasis_03.png';
$image3 = file_get_contents($fileToUpload3);
$diagnosisSupportArguments = new DiagnosisSupportArguments(
    // three images at most
    medias: [
        base64_encode($image1),
        base64_encode($image2),
        base64_encode($image3)
    ]
);
```

Once you've created a `DiagnosisSupportArguments` object, you can send the request as follows:

```php
$medicalDeviceClient = MedicalDeviceClient::createWithBaseUri('https://...');
$response = $medicalDeviceClient->diagnosisSupport(
    $diagnosisSupportArguments, 
    $bearerToken
);
```

The response object, which is an instance of `DiagnosisSupportResponse`, contains several properties with the information returned by the API about the analyzed images:

- `clinicalIndicators`: an object of the `ClinicalIndicators` class with the probabilities of different suspicions, such as `hasCondition` or `malignancy`.
- `patientManagement`: a `PatientManagement` object, or `null`. Only a Legit.Health Plus device 0.0.0.0 or later, reached through the legacy API (legit-health-plus-connector), sends it; the Base device does not. It holds `condition`, a `ProbabilityNode` tree (`probability` from 0 to 100 and child `categories`; read a node with `category('neoplasm', 'malignant', 'melanoma')`), and `referral` (`urgencyDays`, `null` when nothing needs referral, and `isRecommended`). Each item of `imagingAnalysis` has its own `patientManagement` too.
- `dicom`: a `Dicom` object, or `null`. See [DICOM](#dicom).
- `performanceIndicators`: contains the sensitivity, specificity, and entropy values.
- `conclusions`: an array of `Conclusion` objects with the detected pathologies and their probabilities. The total probability is distributed among the detected pathologies.
- `imagingStudySeries`: an array of `ImagingStudySeriesInstance` objects with information related to each image, such as conclusions, performance indicators, and clinical indicators. It also contains a `media` object that includes the modality of the image and whether it passed our Dermatology Image Quality Assessment (DIQA).
- `analysisDuration`: the time spent by the AI model analyzing the image.
- `effectiveDateTime`: the date and time of the report.

## Image Validation Request

The `imageValidation` method takes an `ImageValidationArguments` object with 1 to 5 base64 images, a bearer token, and optional request options. It returns an `ImageValidationResponse` with `analysisDuration` and one `imagingAnalysis` item per image, in request order. Each item holds the `MediaValidity` of its image, with the same shape and values as in `diagnosisSupport`.

```php
$response = $medicalDeviceClient->imageValidation(
    new ImageValidationArguments(medias: [base64_encode($image1)]),
    $bearerToken
);
$isValid = $response->imagingAnalysis[0]->mediaValidity->isValid;
$failedMedias = $response->getIndexOfFailedMedias();
```

## DICOM

`diagnosisSupport` and `imageValidation` also take DICOM Part 10 files. Pass the content type as the second argument. It applies to every file of the request, because one request is either all DICOM or all JPG/PNG. Without it, the request is the same as before.

```php
$response = $medicalDeviceClient->diagnosisSupport(
    new DiagnosisSupportArguments(
        medias: [base64_encode($dicomFile)],
        contentType: MedicalDeviceArguments::CONTENT_TYPE_DICOM
    ),
    $bearerToken
);
foreach ($response->dicom->instances as $instance) {
    // structured_report, pdf_report, source_image or result_image
    file_put_contents($instance->kind . '.dcm', base64_decode($instance->data));
}
$response->dicom->sources[0]->sopInstanceUid; // the files of the request, in its order, as in imagingAnalysis
$response->dicom->warnings; // for example ['DICOM_FILING_ATTRIBUTE_OMITTED']
$response->dicom->omittedAttributes; // the attributes of those warnings, for example ['AccessionNumber'], never their values
$response->dicom->emptyAttributes; // the attributes of DICOM_PATIENT_IDENTITY_EMPTY: 'PatientID', 'PatientName' or both
```

The SDK does not return the DICOM objects of `imageValidation`, and it does not send DICOM files in severity requests.

`warnings` can hold `DICOM_FILING_ATTRIBUTE_OMITTED` (an attribute that archives use to file a study, such as the accession number, breaks the standard and is empty in the results), `DICOM_ATTRIBUTE_OMITTED` (the same for a secondary attribute), `DICOM_PATIENT_IDENTITY_EMPTY` (the ID or the name of the patient is absent or empty in a file, and so in the results: a person has to check whose they are), `DICOM_COLOUR_PROFILE_DROPPED` (the JPEG inside a file has a colour profile that is not valid or not for RGB, so it was analysed without it) and `DICOM_BURNED_IN_ANNOTATION`. The last one is an error by default: the device refuses a file that declares text in its pixels, unless it is set to only warn.

When a DICOM request fails, `RequestException` says why:

- `isDicomRefusal()`: the device refused the files (HTTP 422, or 413 for the size). The same request fails again.
- `isDicomBusy()`: the device has no free slot for DICOM files (HTTP 503 with `DICOM_BUSY`). Send the same request again after `retryAfter` seconds.
- `getDicomErrorCode()`: the device's code in both cases, for example `DICOM_UNSUPPORTED_TRANSFER_SYNTAX`, `DICOM_BURNED_IN_ANNOTATION` or `DICOM_BUSY`. It is `null` for any other failure.

For every request, DICOM or not, `statusCode` is the HTTP status also when the answer is not JSON, such as the page of a proxy; `content` is then `null`. `retryAfter` is the `Retry-After` header in seconds, or `null`.

The files and the returned objects carry patient data. Do not log them, and do not log the content of a failed DICOM request.

This follows the agreed contract of the device. A device version without DICOM refuses the request.

## Severity Assessment Requests

The `severityAssessment` method of the `MedicalDeviceClient` class accepts three arguments:

- An object of the `SeverityAssessmentArguments` class, containing the image whose severity is to be assessed along with the related questionnaires.
- A bearer token obtained by invoking the `login` method.
- An object containing request options such as `timeout`.

### Example: Severity Assessment Request for Psoriasis

Here’s how to send a severity assessment request for a patient diagnosed with psoriasis.

First, create the objects representing the questionnaires used to track the evolution of psoriasis:

```php
use LegitHealth\MedicalDevice\Arguments\Params\ApasiLocalQuestionnaire;
use LegitHealth\Dapi\MediaAnalyzerArguments\Questionnaires\Questionnaires;

// ...

$apasiLocal = new ApasiLocalQuestionnaire(3);
$questionnaires = new Questionnaires([$apasiLocal]);
```

Then, create an object of the `SeverityAssessmentArguments` class:

```php
$fileToUpload = $this->currentDir . '/tests/resources/psoriasis_02.png';
$image = file_get_contents($fileToUpload);
$apasiLocal = new ApasiLocalQuestionnaire(3);
$questionnaires = new Questionnaires([$apasiLocal]);
$severityAssessmentArguments = new SeverityAssessmentArguments(
    base64_encode($image),
    scoringSystems: array_map(
        fn (Questionnaire $questionnaire) => $questionnaire->getName(), 
        $questionnaires->questionnaires
    ),
    questionnaires: $questionnaires,
    knownCondition: new KnownCondition('Psoriasis'),
    bodySiteCode: ParamsBodySiteCode::ArmLeft
);
```

Unlike diagnosis support requests, severity assessment requests support the following additional arguments:

- `scoringSystems`: an array of strings with the names of the scoring systems to be calculated. It supports all codes returned by the `Questionnaire` classes within the `LegitHealth\MedicalDevice\Arguments\Params` namespace.
  
- `questionnaires`: an object of the `Questionnaires` class with the answers required for practitioner or patient input. For psoriasis, the `surface` value is needed when creating an `ApasiLocalQuestionnaire` object.

Once the `SeverityAssessmentArguments` object is created, send the request as follows:

```php
$medicalDeviceClient = MedicalDeviceClient::createWithBaseUri('https://...');
$response = $medicalDeviceClient->severityAssessment(
    $severityAssessmentArguments, 
    $bearerToken
);
```

The response object contains several properties with information returned by the API about the analyzed image:

- `media`: contains the image modality and its validity, including whether it passed the Dermatology Image Quality Assessment (DIQA).
- `patientEvolution`: an array of `PatientEvolutionInstance` objects containing the score for each calculated scoring system along with its corresponding items.
- `analysisDuration`: the time spent by the AI model analyzing the image.

#### The `PatientEvolutionInstance` Class

The `PatientEvolutionInstance` contains all the information about a scoring system, for example, `APASI_LOCAL`.

You can access the value of a scoring system using the `getPatientEvolutionInstance` method:

```php
$apasiLocalScoringSystemValue = $response->getPatientEvolutionInstance(ScoringSystemCode::ApasiLocal);
```

This object contains the following properties:

- `scoringSystemCode`
- `score`: the calculated score for the scoring system.
- `items`: an array of `EvolutionItem` objects representing each item used to calculate the scoring system.
- `attachments`: an array of images that contain an overlay with detections made by the AI model.
- `detections`: an array of `Detection` objects representing each box identifying a lesion detected in the image.

Once you have a `PatientEvolutionInstance` object, you can access the value of each item using the `getEvolutionItem(string $itemCode)` method. Each item contains its code and the calculated value. For example, the `APASI_LOCAL` scoring system includes 4 items: desquamation, erythema, induration, and surface.

Full example:

```php
$apasiLocalScoringSystemValue = $response->getPatientEvolutionInstance(ScoringSystemCode::ApasiLocal);
// score
$apasiLocalScoringSystemValue->score->value
// score interpretation
$apasiLocalScoringSystemValue->score->interpretation
// accessing desquamation item
$apasiLocalScoringSystemValue->getEvolutionItem('desquamation');
$apasiLocalScoringSystemValue->getEvolutionItem('desquamation')->value;
// raw values output by the AI model
$apasiLocalScoringSystemValue->getEvolutionItem('desquamation')->additionalData;
```