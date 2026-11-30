/** API nativa de leitura de códigos (Chrome/Edge no Android e desktop). Declarada aqui: não está no lib.dom. */
export interface DetectedBarcode { rawValue: string }
export interface BarcodeDetectorLike { detect(source: HTMLVideoElement): Promise<DetectedBarcode[]> }
export type BarcodeDetectorCtor = new (options?: { formats?: string[] }) => BarcodeDetectorLike

export const cameraScanSupported = () => typeof window !== 'undefined' && 'BarcodeDetector' in window && Boolean(navigator.mediaDevices?.getUserMedia)
