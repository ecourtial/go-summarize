<?php

namespace App\Enum;

enum PageStatus: string
{
    case WAITING_FOR_DECISION = 'PENDING';
    case DISCARDED = 'DISCARDED';
    case TO_READ = 'TO_READ';
    case TO_SUMMARIZE = 'TO_SUMMARIZE';
    case DONE = 'DONE';

    /*
     * Auto-summarization pipeline (only used when SUMMARIZER_ENABLED is on):
     * TO_SUMMARIZE -> PENDING_CONTENT_EXTRACTION -> CONTENT_EXTRACTED -> PENDING_SUMMARY -> DONE
     * Any step may end in SUMMARY_FAILED once Page::MAX_PROCESSING_ATTEMPTS is reached.
     */
    case PENDING_CONTENT_EXTRACTION = 'PENDING_CONTENT_EXTRACTION';
    case CONTENT_EXTRACTED = 'CONTENT_EXTRACTED';
    case PENDING_SUMMARY = 'PENDING_SUMMARY';
    case SUMMARY_FAILED = 'SUMMARY_FAILED';
}
