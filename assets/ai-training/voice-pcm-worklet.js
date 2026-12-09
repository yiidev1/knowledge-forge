/**
 * AI Order Training — microphone capture for Google Gemini Live (AudioWorklet).
 *
 * Runs in the audio context that records the employee's microphone (16 kHz when the browser allows it) and
 * hands the page fixed-size chunks of mono 16-bit little-endian PCM — the format the Live API documents for
 * its audio input. The page base64-encodes each chunk and streams it over the WebSocket.
 */
class AotPcmCapture extends AudioWorkletProcessor {
    constructor(options) {
        super();
        var given = (options && options.processorOptions) || {};
        this.size = Math.max(160, given.chunkSamples || 640); // 40 ms at 16 kHz
        this.chunk = new Int16Array(this.size);
        this.used = 0;
    }

    process(inputs) {
        var input = inputs[0];
        var channel = input && input[0];
        if (channel) {
            for (var i = 0; i < channel.length; i++) {
                var s = Math.max(-1, Math.min(1, channel[i]));
                this.chunk[this.used++] = s < 0 ? s * 0x8000 : s * 0x7fff;
                if (this.used === this.size) {
                    this.port.postMessage(this.chunk.buffer, [this.chunk.buffer]);
                    this.chunk = new Int16Array(this.size);
                    this.used = 0;
                }
            }
        }
        return true;
    }
}

registerProcessor('aot-pcm-capture', AotPcmCapture);
