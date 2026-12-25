// @author Florent HAZARD <f.hazard@sowapps.com>
// Runs in the sound thread of the browser. Hands over what the microphone gives, nothing else.
registerProcessor('sohub-recorder', class extends AudioWorkletProcessor {
    // About sixteen messages a second. One for each block would keep the page busy for nothing.
    held = new Float32Array(1024);
    size = 0;
    process(inputs) {
        const [channel] = inputs[0];
        if (!channel) return true;
        this.held.set(channel,this.size);
        this.size += channel.length;
        if (this.size === this.held.length) {
            this.port.postMessage(this.held.slice(0));
            this.size = 0;
        }
        return true;
    }
});
