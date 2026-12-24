/**
 * @phoenixpev/anagnosis/workers/tesseract — Browser WASM OCR worker entry stub.
 * Exports strict message contracts and guards message registration to worker globals only.
 */

import type { OcrPageResult, OcrProfile } from '../types';

export type WorkerRequest =
  | {
      type: 'init';
      request_id: string;
      languages: string[];
      worker_path?: string;
      core_path?: string;
      lang_path?: string;
    }
  | {
      type: 'recognize';
      request_id: string;
      page_number: number;
      image: ArrayBuffer | Blob | ImageData;
      profile?: OcrProfile;
      languages?: string[];
    }
  | {
      type: 'cancel';
      request_id: string;
    }
  | {
      type: 'terminate';
      request_id: string;
    };

export type WorkerResponse =
  | {
      type: 'ready';
      request_id: string;
      languages: string[];
      engine: 'browser_wasm';
    }
  | {
      type: 'progress';
      request_id: string;
      page_number: number;
      progress: number;
      status: string;
    }
  | {
      type: 'result';
      request_id: string;
      page_number: number;
      page: OcrPageResult;
    }
  | {
      type: 'cancelled';
      request_id: string;
    }
  | {
      type: 'error';
      request_id: string;
      code: 'worker_not_implemented' | 'invalid_request' | 'engine_error' | 'cancelled';
      message: string;
    };

interface WorkerScopeLike {
  onmessage: ((event: MessageEvent<WorkerRequest>) => void) | null;
  postMessage: (message: WorkerResponse) => void;
}

function isWorkerRequest(value: unknown): value is WorkerRequest {
  if (typeof value !== 'object' || value === null) {
    return false;
  }

  const candidate = value as Record<string, unknown>;
  return typeof candidate['type'] === 'string' && typeof candidate['request_id'] === 'string';
}

const workerScope =
  typeof self !== 'undefined' &&
  typeof (self as unknown as { document?: unknown }).document === 'undefined' &&
  typeof self.postMessage === 'function'
    ? (self as unknown as WorkerScopeLike)
    : null;

if (workerScope !== null) {
  workerScope.onmessage = (event: MessageEvent<WorkerRequest>): void => {
    const payload: unknown = event.data;

    if (!isWorkerRequest(payload)) {
      workerScope.postMessage({
        type: 'error',
        request_id: 'unknown',
        code: 'invalid_request',
        message: 'Worker message must include string type and request_id fields.',
      });
      return;
    }

    const requestId = payload.request_id;

    switch (payload.type) {
      case 'cancel':
      case 'terminate':
        workerScope.postMessage({
          type: 'cancelled',
          request_id: requestId,
        });
        return;

      case 'init':
      case 'recognize':
        workerScope.postMessage({
          type: 'error',
          request_id: requestId,
          code: 'worker_not_implemented',
          message: 'Browser WASM OCR pipeline is not implemented in this skeleton worker.',
        });
        return;

      default:
        workerScope.postMessage({
          type: 'error',
          request_id: requestId,
          code: 'invalid_request',
          message: 'Unsupported worker request type.',
        });
    }
  };
}
