<?php

declare(strict_types=1);

// Generated from OpenAPI 0.8.0 (fcf704e4e868). Do not edit manually.

namespace SporkRun;

final class Constants
{
    public const API_VERSION = "0.8.0";
    public const DEFAULT_BASE_URL = 'https://api.spork.run';

    public const ENDPOINT_BALANCE = '/v1/balance';
    public const ENDPOINT_ESTIMATE = '/v1/estimate';
    public const ENDPOINT_JOBS = '/v1/jobs';
    public const ENDPOINT_USAGE = '/v1/usage';
    public const ENDPOINT_BILLING_PACKS = '/v1/billing/packs';
    public const ENDPOINT_BG_REMOVE = '/v1/bg-remove';
    public const ENDPOINT_IMAGE = '/v1/image';
    public const ENDPOINT_PDF = '/v1/pdf';
    public const ENDPOINT_SCREENSHOT = '/v1/screenshot';
    public const ENDPOINT_MARKDOWN = '/v1/markdown';
    public const ENDPOINT_EXTRACT = '/v1/extract';
    public const ENDPOINT_TRANSCRIBE = '/v1/transcribe';
    public const ENDPOINT_IMAGE_GENERATE = '/v1/image-generate';
    public const ENDPOINT_WEBHOOK_SECRET = '/v1/webhooks/secret';
    public const ENDPOINT_WEBHOOK_SECRET_ROTATE = '/v1/webhooks/secret/rotate';
    public const ENDPOINT_WEBHOOK_TEST = '/v1/webhooks/test';
    public const ENDPOINT_WEBHOOK_DELIVERIES = '/v1/webhooks/deliveries';

    public const TOOL_BG_REMOVE = 'bg_remove';
    public const TOOL_IMAGE_TRANSFORM = 'image_transform';
    public const TOOL_HTML_TO_PDF = 'html_to_pdf';
    public const TOOL_SCREENSHOT = 'screenshot';
    public const TOOL_URL_TO_MARKDOWN = 'url_to_markdown';
    public const TOOL_URL_TO_JSON = 'url_to_json';
    public const TOOL_TRANSCRIBE = 'transcribe';
    public const TOOL_IMAGE_GENERATE = 'image_generate';

    public const JOB_STATUS_RUNNING = 'running';
    public const JOB_STATUS_SUCCEEDED = 'succeeded';
    public const JOB_STATUS_FAILED = 'failed';
    public const JOB_STATUS_EXPIRED = 'expired';

    public const FLUX_MODEL_KLEIN_4B = 'klein-4b';
    public const FLUX_MODEL_KLEIN_9B = 'klein-9b';
    public const FLUX_MODEL_DEV = 'dev';

    public const ASPECT_RATIO_R_1_1 = '1:1';
    public const ASPECT_RATIO_R_16_9 = '16:9';
    public const ASPECT_RATIO_R_9_16 = '9:16';
    public const ASPECT_RATIO_R_4_3 = '4:3';
    public const ASPECT_RATIO_R_3_4 = '3:4';
    public const ASPECT_RATIO_R_3_2 = '3:2';
    public const ASPECT_RATIO_R_2_3 = '2:3';
    public const ASPECT_RATIO_R_4_5 = '4:5';
    public const ASPECT_RATIO_R_5_4 = '5:4';
    public const ASPECT_RATIO_R_21_9 = '21:9';

    public const IMAGE_RESOLUTION_STANDARD = 'standard';
    public const IMAGE_RESOLUTION_HD = 'hd';

    public const VIEWPORT_PRESET_DESKTOP = 'desktop';
    public const VIEWPORT_PRESET_TABLET = 'tablet';
    public const VIEWPORT_PRESET_MOBILE = 'mobile';

    public const IMAGE_FORMAT_PNG = 'png';
    public const IMAGE_FORMAT_JPEG = 'jpeg';
    public const IMAGE_FORMAT_WEBP = 'webp';
    public const IMAGE_FORMAT_AVIF = 'avif';

    public const SCREENSHOT_TYPE_PNG = 'png';
    public const SCREENSHOT_TYPE_JPEG = 'jpeg';
    public const SCREENSHOT_TYPE_WEBP = 'webp';

    public const FIT_MODE_SCALE_DOWN = 'scale-down';
    public const FIT_MODE_CONTAIN = 'contain';
    public const FIT_MODE_COVER = 'cover';
    public const FIT_MODE_CROP = 'crop';
    public const FIT_MODE_PAD = 'pad';
    public const FIT_MODE_SCALE_UP = 'scale-up';

    public const WATERMARK_POSITION_TOP_LEFT = 'top-left';
    public const WATERMARK_POSITION_TOP_RIGHT = 'top-right';
    public const WATERMARK_POSITION_BOTTOM_LEFT = 'bottom-left';
    public const WATERMARK_POSITION_BOTTOM_RIGHT = 'bottom-right';
    public const WATERMARK_POSITION_CENTER = 'center';
    public const WATERMARK_POSITION_TILE = 'tile';

    public const WAIT_UNTIL_LOAD = 'load';
    public const WAIT_UNTIL_DOMCONTENTLOADED = 'domcontentloaded';
    public const WAIT_UNTIL_NETWORKIDLE0 = 'networkidle0';
    public const WAIT_UNTIL_NETWORKIDLE2 = 'networkidle2';

    public const MEDIA_TYPE_SCREEN = 'screen';
    public const MEDIA_TYPE_PRINT = 'print';

    public const MARKDOWN_SOURCE_AUTO = 'auto';
    public const MARKDOWN_SOURCE_PAGE = 'page';
    public const MARKDOWN_SOURCE_DOCUMENT = 'document';

    public const TRANSCRIBE_TASK_TRANSCRIBE = 'transcribe';
    public const TRANSCRIBE_TASK_TRANSLATE = 'translate';

    public const TRANSCRIBE_TIMESTAMPS_NONE = 'none';
    public const TRANSCRIBE_TIMESTAMPS_SEGMENT = 'segment';
    public const TRANSCRIBE_TIMESTAMPS_WORD = 'word';

    public const TRANSCRIBE_FORMAT_JSON = 'json';
    public const TRANSCRIBE_FORMAT_TEXT = 'text';
    public const TRANSCRIBE_FORMAT_SRT = 'srt';
    public const TRANSCRIBE_FORMAT_VTT = 'vtt';

}
