{{-- Urban Goodz Digital Human Executive Host Component for Monique (chief_of_staff
     persona -- display name swapped from "Skylar"; internal JS ids/function names
     below still say "skylar" for wiring continuity, that's cosmetic only). --}}
<div class="ug-digital-human-card" data-persona="chief_of_staff" style="background: linear-gradient(135deg, #1F3A5F 0%, #0F1E33 100%); border-radius: 16px; padding: 0; color: #fff; position: relative; overflow: hidden; box-shadow: 0 10px 25px rgba(31,58,95,0.3);">
    <div class="ug-ambient-overlay" style="position: absolute; top: -50px; right: -50px; width: 220px; height: 220px; background: radial-gradient(circle, rgba(140,158,255,0.2) 0%, rgba(0,0,0,0) 70%); border-radius: 50%; pointer-events: none;"></div>

    <div class="row align-items-center no-gutters" style="padding: 24px;">
        <!-- Real photographed avatar -- expression-swapped by conversation state, not a monogram/placeholder -->
        <div class="col-md-3 text-center mb-3 mb-md-0">
            <div class="ug-avatar-host-container" style="position: relative; width: 140px; height: 140px; margin: 0 auto; border-radius: 16px; border: 2px solid rgba(140,158,255,0.5); overflow: hidden; background: rgba(255,255,255,0.05);">
                <img id="skylar-avatar-img"
                     src="{{ asset('public/assets/image/personas/monique_face_neutral.png') }}"
                     alt="{{ $persona['display_name'] ?? 'Monique' }}"
                     style="width: 100%; height: 100%; object-fit: cover; transition: opacity 180ms ease;">
                <span class="badge badge-success ug-viseme-badge" style="position: absolute; bottom: 6px; right: 6px; font-size: 10px; border: 2px solid #0F1E33;">
                    <i class="tio-voice"></i> Live
                </span>
            </div>
        </div>

        <div class="col-md-9">
            <div class="d-flex align-items-center justify-content-between">
                <div>
                    <span class="badge badge-soft-light text-uppercase tracking-wider" style="font-size: 11px; letter-spacing: 1px; color: #8C9EFF; background: rgba(140,158,255,0.15);">
                        {{ $persona['role_title'] ?? 'Chief of Staff' }}
                    </span>
                    <h3 class="text-white mb-1 font-weight-bold mt-1">{{ $persona['display_name'] ?? 'Monique' }}</h3>
                </div>
            </div>

            @if($narration['available'] ?? false)
                <p id="skylar-narrative-text" class="mt-2 text-white-90" style="font-size: 15px; line-height: 1.6;">
                    {{ $narration['text'] }}
                </p>
                <small class="text-white-50">{{ translate('Briefed from live records at') }} {{ $narration['generated_at'] ?? '' }}</small>
            @else
                <p id="skylar-narrative-text" class="mt-2 text-white-50" style="font-size: 15px; line-height: 1.6;">
                    {{ translate('The spoken brief is unavailable right now. The figures below are live; nothing has been summarised on your behalf.') }}
                </p>
                <small class="text-white-50">
                    {{ translate('Reason') }}: <code class="text-white-50">{{ $narration['reason'] ?? 'unknown' }}</code>
                </small>
            @endif

            <div class="d-flex align-items-center mt-3 gap-2">
                <button type="button" id="skylar-speak-btn" class="btn btn-sm btn-light font-weight-semibold mr-2" onclick="triggerSkylarSpeech(this)">
                    <i class="tio-volume-up mr-1"></i> Hear Executive Brief
                </button>
            </div>
        </div>
    </div>

    <!-- Real conversation with Monique -->
    <div style="background: rgba(0,0,0,0.25); border-top: 1px solid rgba(255,255,255,0.08); padding: 16px 24px;">
        <div id="skylar-chat-log" style="max-height: 220px; overflow-y: auto; margin-bottom: 10px; display: none;"></div>

        <div class="d-flex align-items-center" style="gap: 8px;">
            <input id="skylar-chat-input" type="text" placeholder="Ask Monique about today's business..."
                   style="flex: 1; background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.15); border-radius: 10px; color: #fff; padding: 10px 14px; font-size: 14px;"
                   onkeydown="if(event.key==='Enter'){askSkylar();}">
            <button type="button" id="skylar-mic-btn" class="btn btn-sm" style="background: rgba(255,255,255,0.1); color: #fff; border-radius: 10px;" onclick="toggleSkylarListening()" title="Talk to Monique">
                <i class="tio-microphone"></i>
            </button>
            <button type="button" class="btn btn-sm btn-light font-weight-semibold" onclick="askSkylar()">
                {{ translate('Ask') }}
            </button>
        </div>
        <small id="skylar-chat-status" class="text-white-50 d-block mt-1"></small>
    </div>
</div>

<script src="{{ asset('public/assets/admin/js/ug-persona-animator.js') }}"></script>
<script>
(function () {
    const sessionId = 'skylar-' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
    const chatLog = document.getElementById('skylar-chat-log');
    const input = document.getElementById('skylar-chat-input');
    const statusEl = document.getElementById('skylar-chat-status');
    const avatarImg = document.getElementById('skylar-avatar-img');
    const assetBase = '{{ asset("public/assets/image/personas/monique_face_") }}';

    // Alive, not a slideshow: breathes while idle, expression follows the conversation, and her mouth
    // and posture move while she speaks (see ug-persona-animator.js).
    const anim = new window.UgPersonaAnimator({
        img: avatarImg,
        host: document.querySelector('.ug-avatar-host-container'),
        assetBase: assetBase,
    });
    window.ugPersonaAnimator = anim;

    function setExpression(bucket) { anim.setExpression(bucket); }

    // A typed answer is "said" with a brief talking animation sized to its length.
    function talkFor(text, urgent) {
        if (urgent) { anim.setExpression('concerned'); }
        anim.startSpeaking();
        setTimeout(function () { anim.stopSpeaking(); }, Math.min(1200 + String(text).length * 28, 7000));
    }

    function appendMessage(role, text) {
        chatLog.style.display = 'block';
        const bubble = document.createElement('div');
        bubble.style.margin = '6px 0';
        bubble.style.fontSize = '13.5px';
        bubble.style.lineHeight = '1.4';
        bubble.style.color = role === 'user' ? '#8C9EFF' : '#fff';
        bubble.innerHTML = '<strong>' + (role === 'user' ? 'You' : 'Monique') + ':</strong> ' + text.replace(/</g, '&lt;');
        chatLog.appendChild(bubble);
        chatLog.scrollTop = chatLog.scrollHeight;
    }

    window.askSkylar = function (overrideText) {
        const query = (overrideText || input.value || '').trim();
        if (!query) return;
        input.value = '';
        appendMessage('user', query);
        setExpression('thinking');
        statusEl.innerText = 'Monique is thinking...';

        fetch('{{ route("admin.urban-goodz.ai-chief-of-staff.chat") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Accept': 'application/json',
            },
            body: JSON.stringify({ query: query, session_id: sessionId }),
        })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                const text = (data.data && data.data.response) || 'Monique could not process that request.';
                appendMessage('assistant', text);
                talkFor(text, !!(data.data && data.data.flagged_as_urgent));
                statusEl.innerText = '';
            })
            .catch(function () {
                appendMessage('assistant', "Couldn't reach the AI service. No action was taken.");
                setExpression('concerned');
                statusEl.innerText = '';
            });
    };

    // Real Web Speech API voice input -- no server dependency, browser-native.
    let recognition = null;
    let listening = false;
    const SpeechRecognitionImpl = window.SpeechRecognition || window.webkitSpeechRecognition;
    const micBtn = document.getElementById('skylar-mic-btn');

    if (SpeechRecognitionImpl) {
        recognition = new SpeechRecognitionImpl();
        recognition.continuous = false;
        recognition.interimResults = true;
        recognition.lang = 'en-US';

        recognition.onresult = function (event) {
            let transcript = '';
            for (let i = 0; i < event.results.length; i++) {
                transcript += event.results[i][0].transcript;
            }
            input.value = transcript;
        };
        recognition.onend = function () {
            listening = false;
            micBtn.style.background = 'rgba(255,255,255,0.1)';
            if (input.value.trim()) window.askSkylar();
        };
        recognition.onerror = function () {
            listening = false;
            micBtn.style.background = 'rgba(255,255,255,0.1)';
            statusEl.innerText = "Couldn't hear that -- try typing instead.";
        };
    }

    window.toggleSkylarListening = function () {
        if (!recognition) {
            statusEl.innerText = 'Voice input is not supported in this browser.';
            return;
        }
        if (listening) {
            recognition.stop();
            return;
        }
        setExpression('listening');
        statusEl.innerText = 'Listening...';
        micBtn.style.background = '#E5484D';
        listening = true;
        recognition.start();
    };
})();

/**
 * On-device speech for Monique, via the browser's built-in synthesizer.
 *
 * No API key, no credits, no per-request cost and no network round trip. This
 * is the web counterpart of the customer app's LocalTtsVoiceEngine, and it is
 * what makes the cloud gateway optional rather than mandatory.
 *
 * Speech is synthesized from the live brief text at call time - nothing here
 * plays prerecorded audio.
 *
 * Returns true when it took responsibility for speaking.
 */
/**
 * Pick a female en-US voice.
 *
 * getVoices() is populated ASYNCHRONOUSLY in Chrome: on the first call of a
 * page load it returns an EMPTY array and only fills in once the engine
 * fires `voiceschanged`. The previous version read it synchronously, so on
 * the first utterance `preferred` was always undefined, no voice was
 * assigned, and Chrome fell back to the OS default - which on Windows is
 * Microsoft David, a male voice. That is why Monique came out sounding like
 * a man. Resolving through the event fixes the first call as well as
 * subsequent ones.
 */
function pickFemaleVoice() {
    return new Promise((resolve) => {
        const choose = () => {
            const voices = window.speechSynthesis.getVoices() || [];
            if (!voices.length) return null;
            return voices.find(v =>
                /en(-|_)US/i.test(v.lang) && /female|samantha|zira|aria|jenny|michelle|catherine/i.test(v.name)
            ) || voices.find(v => /en(-|_)US/i.test(v.lang)) || null;
        };

        const immediate = choose();
        if (immediate) { resolve(immediate); return; }

        // Wait for the engine to publish its list, but never hang the caller.
        let settled = false;
        const finish = (v) => { if (!settled) { settled = true; resolve(v); } };
        const onChanged = () => {
            window.speechSynthesis.removeEventListener('voiceschanged', onChanged);
            finish(choose());
        };
        window.speechSynthesis.addEventListener('voiceschanged', onChanged);
        setTimeout(() => {
            window.speechSynthesis.removeEventListener('voiceschanged', onChanged);
            finish(choose());
        }, 1000);
    });
}

async function speakLocally(text, statusEl) {
    if (!('speechSynthesis' in window) || !text) return false;

    try {
        window.speechSynthesis.cancel();

        const utterance = new SpeechSynthesisUtterance(text);
        // Monique is the executive voice: lower and measured, matching the
        // pitch/rate split used for her in the customer app.
        utterance.pitch = 0.92;
        utterance.rate = 0.96;
        utterance.lang = 'en-US';

        const preferred = await pickFemaleVoice();
        if (preferred) utterance.voice = preferred;

        if (statusEl) statusEl.innerText = 'Speaking (on-device)...';
        const anim = window.ugPersonaAnimator;
        utterance.onstart = () => { if (anim) anim.startSpeaking(); };
        utterance.onboundary = () => { if (anim) anim.pulse(); };
        utterance.onend = () => { if (statusEl) statusEl.innerText = ''; if (anim) anim.stopSpeaking(); };
        utterance.onerror = () => { if (statusEl) statusEl.innerText = ''; if (anim) anim.stopSpeaking(); };

        window.speechSynthesis.speak(utterance);
        return true;
    } catch (e) {
        console.error('On-device speech failed:', e);
        return false;
    }
}

function triggerSkylarSpeech(btn) {
    const statusEl = document.getElementById('skylar-chat-status');
    const text = (document.getElementById('skylar-narrative-text').innerText || '').trim();
    if (!text) return;

    if (btn) btn.disabled = true;
    if (statusEl) statusEl.innerText = 'Generating audio...';

    fetch('{{ route("admin.urban-goodz.ai-chief-of-staff.speak") }}', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'Accept': 'audio/mpeg, application/json'
        },
        body: JSON.stringify({ text: text })
    })
    .then(res => {
        const contentType = res.headers.get('Content-Type') || '';
        if (!res.ok || contentType.indexOf('audio') === -1) {
            return res.json().then(data => {
                throw new Error((data && data.message) || 'Voice could not be generated right now.');
            });
        }
        return res.blob();
    })
    .then(blob => {
        const url = URL.createObjectURL(blob);
        const audio = new Audio(url);
        const anim = window.ugPersonaAnimator;
        const done = () => { URL.revokeObjectURL(url); if (anim) anim.stopSpeaking(); };
        audio.addEventListener('ended', done);
        audio.addEventListener('pause', () => { if (anim) anim.stopSpeaking(); });
        audio.addEventListener('error', done);
        if (statusEl) statusEl.innerText = '';
        // Lips follow the real voice loudness of the audio she is playing.
        return audio.play().then(() => { if (anim) anim.startSpeaking(audio); });
    })
    .catch(async err => {
        // The cloud gateway is an upgrade, not a requirement.
        //
        // When it fails - it was returning HTTP 502 in production, which left
        // Monique completely mute - fall back to the browser's own speech
        // synthesis. That is on-device, free, needs no API key and no network,
        // and mirrors what the customer app does with the Android platform TTS
        // engine (see core/voice_engine_selector.dart there).
        //
        // speakLocally is async (it waits on `voiceschanged` to resolve a
        // female voice), so this must await it: a bare truthiness check on the
        // returned Promise is always true and would swallow the error message
        // even when speech never started.
        console.warn('Digital Human cloud voice unavailable, using on-device speech:', err);
        if (await speakLocally(text, statusEl)) return;
        if (statusEl) statusEl.innerText = err.message || "Couldn't play the brief right now.";
    })
    .finally(() => {
        if (btn) btn.disabled = false;
    });
}
</script>
