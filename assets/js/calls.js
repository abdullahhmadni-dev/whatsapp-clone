(() => {
    'use strict';

    const config = window.WHATSAPP_CALL_CONFIG;
    if (!config) return;

    const apiUrl = config.apiUrl;
    const chatId = Number(config.chatId);
    const currentUserId = Number(config.currentUserId);
    const otherUserId = Number(config.otherUserId);
    const otherName = config.otherName || 'Contact';
    const csrfToken = config.csrfToken;

    const modal = document.getElementById('callModal');
    const title = document.getElementById('callTitle');
    const statusText = document.getElementById('callStatus');
    const localVideo = document.getElementById('localCallVideo');
    const remoteVideo = document.getElementById('remoteCallVideo');
    const remoteAvatar = document.getElementById('callRemoteAvatar');
    const acceptButton = document.getElementById('acceptCall');
    const rejectButton = document.getElementById('rejectCall');
    const endButton = document.getElementById('endCall');
    const muteButton = document.getElementById('muteCall');
    const cameraButton = document.getElementById('cameraCall');
    const closeButton = document.getElementById('closeCall');

    const audioButton = document.getElementById('startAudioCall');
    const videoButton = document.getElementById('startVideoCall');

    let activeCall = null;
    let peer = null;
    let localStream = null;
    let remoteStream = null;
    let isCaller = false;
    let remoteUserId = 0;
    let callType = 'voice';
    let pollHandle = null;
    let clockHandle = null;
    let startedAt = null;
    let muted = false;
    let cameraOff = false;
    let pendingCandidates = [];
    let pollBusy = false;
    let processingSignals = false;

    async function request(action, values = {}) {
        const body = new FormData();
        body.append('csrf_token', csrfToken);
        body.append('action', action);
        Object.entries(values).forEach(([key, value]) => {
            body.append(key, typeof value === 'object' ? JSON.stringify(value) : String(value));
        });

        const response = await fetch(apiUrl, {
            method: 'POST',
            body,
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });

        let result;
        try {
            result = await response.json();
        } catch {
            throw new Error('Server returned an invalid response. Check PHP errors.');
        }

        if (!response.ok || !result.success) {
            throw new Error(result.message || 'Calling request failed.');
        }
        return result;
    }

    function showModal(type, name, state) {
        modal.classList.add('visible');
        modal.setAttribute('aria-hidden', 'false');
        title.textContent = type === 'video' ? 'Video call' : 'Audio call';
        remoteAvatar.textContent = (name || 'C').trim().charAt(0).toUpperCase();
        statusText.textContent = state;
        localVideo.classList.toggle('hidden', type !== 'video');
        remoteVideo.classList.toggle('hidden', type !== 'video');
        acceptButton.classList.toggle('hidden', state !== 'Incoming call');
        rejectButton.classList.toggle('hidden', state !== 'Incoming call');
        endButton.classList.toggle('hidden', state === 'Incoming call');
        muteButton.classList.toggle('hidden', state === 'Incoming call');
        cameraButton.classList.toggle('hidden', type !== 'video' || state === 'Incoming call');
    }

    function setStatus(text) {
        statusText.textContent = text;
    }

    function startClock() {
        startedAt = Date.now();
        clearInterval(clockHandle);
        clockHandle = setInterval(() => {
            const seconds = Math.floor((Date.now() - startedAt) / 1000);
            const mm = String(Math.floor(seconds / 60)).padStart(2, '0');
            const ss = String(seconds % 60).padStart(2, '0');
            setStatus(`${mm}:${ss}`);
        }, 1000);
    }

    async function getMedia(type) {
        if (!navigator.mediaDevices?.getUserMedia) {
            throw new Error('This browser does not support camera/microphone access.');
        }
        return navigator.mediaDevices.getUserMedia({
            audio: true,
            video: type === 'video'
                ? { width: { ideal: 1280 }, height: { ideal: 720 } }
                : false
        });
    }

    function createPeer() {
        peer = new RTCPeerConnection({
            iceServers: [
                { urls: 'stun:stun.l.google.com:19302' },
                { urls: 'stun:stun1.l.google.com:19302' }
            ]
        });

        remoteStream = new MediaStream();
        remoteVideo.srcObject = remoteStream;

        peer.ontrack = event => {
            event.streams[0].getTracks().forEach(track => {
                if (!remoteStream.getTracks().some(t => t.id === track.id)) {
                    remoteStream.addTrack(track);
                }
            });
            remoteVideo.play().catch(() => {});
            setStatus('Connected');
            if (!startedAt) startClock();
        };

        peer.onicecandidate = event => {
            if (event.candidate && activeCall && remoteUserId) {
                sendSignal('candidate', event.candidate.toJSON()).catch(console.error);
            }
        };

        peer.onconnectionstatechange = () => {
            if (!peer) return;
            if (peer.connectionState === 'connected') {
                setStatus('Connected');
                if (!startedAt) startClock();
            } else if (['failed', 'disconnected'].includes(peer.connectionState)) {
                setStatus('Connection interrupted...');
            }
        };

        if (localStream) {
            localStream.getTracks().forEach(track => peer.addTrack(track, localStream));
        }
    }

    async function sendSignal(type, data) {
        await request('signal', {
            call_id: activeCall,
            receiver_id: remoteUserId,
            signal_type: type,
            signal_data: data
        });
    }

    async function flushCandidates() {
        if (!peer?.remoteDescription) return;
        const queue = pendingCandidates.splice(0);
        for (const candidate of queue) {
            try {
                await peer.addIceCandidate(new RTCIceCandidate(candidate));
            } catch (error) {
                console.warn('ICE candidate could not be added:', error);
            }
        }
    }

    async function handleSignal(signal) {
        if (!peer || !activeCall) return;

        if (signal.signal_type === 'offer') {
            await peer.setRemoteDescription(new RTCSessionDescription(signal.signal_data));
            await flushCandidates();

            const answer = await peer.createAnswer();
            await peer.setLocalDescription(answer);
            await sendSignal('answer', peer.localDescription.toJSON());
            setStatus('Connecting...');
            return;
        }

        if (signal.signal_type === 'answer' && isCaller) {
            await peer.setRemoteDescription(new RTCSessionDescription(signal.signal_data));
            await flushCandidates();
            setStatus('Connecting...');
            return;
        }

        if (signal.signal_type === 'candidate') {
            if (!peer.remoteDescription) {
                pendingCandidates.push(signal.signal_data);
            } else {
                try {
                    await peer.addIceCandidate(new RTCIceCandidate(signal.signal_data));
                } catch (error) {
                    console.warn('ICE candidate could not be added:', error);
                }
            }
        }
    }

    async function startCall(type) {
        if (activeCall) return;

        audioButton.disabled = true;
        videoButton.disabled = true;

        try {
            const result = await request('start', {
                chat_id: chatId,
                call_type: type === 'video' ? 'video' : 'voice'
            });

            activeCall = Number(result.call_id);
            remoteUserId = Number(result.receiver_id);
            callType = type === 'video' ? 'video' : 'voice';
            isCaller = true;

            showModal(callType, otherName, 'Calling...');
            localStream = await getMedia(callType);
            localVideo.srcObject = localStream;
            createPeer();

            const offer = await peer.createOffer();
            await peer.setLocalDescription(offer);
            await sendSignal('offer', peer.localDescription.toJSON());

            setStatus('Ringing...');
            beginPolling();
        } catch (error) {
            alert(error.message);
            await finishCall(true);
        } finally {
            audioButton.disabled = false;
            videoButton.disabled = false;
        }
    }

    async function acceptCall() {
        if (!activeCall) return;
        acceptButton.disabled = true;

        try {
            await request('answer', { call_id: activeCall });
            localStream = await getMedia(callType);
            localVideo.srcObject = localStream;
            createPeer();
            showModal(callType, title.dataset.name || 'Caller', 'Connecting...');
            beginPolling();
        } catch (error) {
            alert(error.message);
            await finishCall(true);
        } finally {
            acceptButton.disabled = false;
        }
    }

    async function rejectCall() {
        if (!activeCall) return;
        try {
            await request('reject', { call_id: activeCall });
        } catch (error) {
            console.warn(error);
        }
        await cleanup();
    }

    async function finishCall(notifyServer = true) {
        if (activeCall && notifyServer) {
            try {
                await request('end', { call_id: activeCall });
            } catch (error) {
                console.warn('Unable to end call on server:', error);
            }
        }
        await cleanup();
    }

    async function cleanup() {
        clearInterval(pollHandle);
        clearInterval(clockHandle);
        pollHandle = null;
        clockHandle = null;

        if (peer) {
            peer.ontrack = null;
            peer.onicecandidate = null;
            peer.close();
            peer = null;
        }

        if (localStream) {
            localStream.getTracks().forEach(track => track.stop());
            localStream = null;
        }

        if (remoteStream) {
            remoteStream.getTracks().forEach(track => track.stop());
            remoteStream = null;
        }

        localVideo.srcObject = null;
        remoteVideo.srcObject = null;
        activeCall = null;
        remoteUserId = 0;
        startedAt = null;
        pendingCandidates = [];
        isCaller = false;
        muted = false;
        cameraOff = false;

        modal.classList.remove('visible');
        modal.setAttribute('aria-hidden', 'true');
        acceptButton.classList.remove('hidden');
        rejectButton.classList.remove('hidden');
        endButton.classList.remove('hidden');
        muteButton.classList.remove('hidden');
        cameraButton.classList.remove('hidden');
        muteButton.textContent = 'Mute';
        cameraButton.textContent = 'Camera off';
    }

    async function poll() {
        if (pollBusy) return;
        pollBusy = true;

        try {
            const result = await request('poll', { call_id: activeCall || 0 });

            if (!activeCall && result.incoming_call) {
                const incoming = result.incoming_call;
                activeCall = Number(incoming.call_id);
                remoteUserId = Number(incoming.caller_id);
                callType = incoming.call_type;
                isCaller = false;
                title.dataset.name = incoming.display_name || incoming.username || 'Caller';
                showModal(callType, title.dataset.name, 'Incoming call');
                return;
            }

            if (activeCall) {
                if (['ended', 'missed', 'rejected', 'failed'].includes(result.call_status)) {
                    const message = result.call_status === 'rejected'
                        ? 'Call was declined'
                        : result.call_status === 'missed'
                            ? 'Call was not answered'
                            : 'Call ended';
                    setStatus(message);
                    setTimeout(() => cleanup(), 1200);
                    return;
                }

                if (result.call_status === 'answered' && isCaller && !startedAt) {
                    setStatus('Connecting...');
                }

                if (!processingSignals && result.signals?.length) {
                    processingSignals = true;
                    try {
                        for (const signal of result.signals) {
                            await handleSignal(signal);
                        }
                    } finally {
                        processingSignals = false;
                    }
                }
            }
        } catch (error) {
            console.error('Call polling error:', error);
        } finally {
            pollBusy = false;
        }
    }

    function beginPolling() {
        clearInterval(pollHandle);
        poll();
        pollHandle = setInterval(poll, 900);
    }

    audioButton?.addEventListener('click', () => startCall('voice'));
    videoButton?.addEventListener('click', () => startCall('video'));
    acceptButton?.addEventListener('click', acceptCall);
    rejectButton?.addEventListener('click', rejectCall);
    endButton?.addEventListener('click', () => finishCall(true));
    closeButton?.addEventListener('click', () => {
        if (activeCall) finishCall(true);
        else cleanup();
    });

    muteButton?.addEventListener('click', () => {
        if (!localStream) return;
        muted = !muted;
        localStream.getAudioTracks().forEach(track => track.enabled = !muted);
        muteButton.textContent = muted ? 'Unmute' : 'Mute';
    });

    cameraButton?.addEventListener('click', () => {
        if (!localStream) return;
        cameraOff = !cameraOff;
        localStream.getVideoTracks().forEach(track => track.enabled = !cameraOff);
        cameraButton.textContent = cameraOff ? 'Camera on' : 'Camera off';
    });

    // Check for incoming calls even when this chat is not currently calling.
    beginPolling();

    window.addEventListener('beforeunload', () => {
        if (localStream) localStream.getTracks().forEach(track => track.stop());
    });
})();
