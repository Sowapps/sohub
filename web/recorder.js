// @author Florent HAZARD <f.hazard@sowapps.com>
// Runs in the sound thread of the browser. Hands over what the microphone gives, nothing else.
registerProcessor('sohub-recorder', class extends AudioWorkletProcessor {
    constructor() {
        super();
        this.port.onmessage = ({data})=>{
            if (!data?.erase) return;
            this.size = 0;
            this.port.postMessage({erased:data.erase});
        };
    }
    // About sixteen messages a second. One for each block would keep the page busy for nothing.
    held = new Float32Array(1024);
    size = 0;
    process(inputs) {
        const [channel] = inputs[0];
        if (!channel) return true;
        // A render block can straddle the batch boundary or change size.
        // A RangeError here would silence the worklet for the rest of the recording.
        for (let at = 0; at < channel.length;) {
            const take = Math.min(this.held.length-this.size,channel.length-at);
            this.held.set(take === channel.length ? channel : channel.subarray(at,at+take),this.size);
            this.size += take;
            at += take;
            if (this.size === this.held.length) {
                this.port.postMessage(this.held);
                this.size = 0;
            }
        }
        return true;
    }
});
