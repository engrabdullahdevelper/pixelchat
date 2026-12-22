
document.addEventListener("DOMContentLoaded", () => {

    const app = document.getElementById("chatApp");
    if (!app) return;

    const input = document.getElementById("messageInput");
    const sendBtn = document.querySelector(".send-btn");
    const area = document.getElementById("messagesArea");

    const attachBtn = document.getElementById("attachBtn");
    const fileInput = document.getElementById("fileInput");

    const progressBox = document.getElementById("uploadProgress");
    const progressName = document.getElementById("uploadFileName");
    const progressPercent = document.getElementById("uploadPercentage");
    const progressBar = document.getElementById("uploadProgressBar");
    const progressStatus = document.getElementById("uploadStatus");

    const role = app.dataset.role;
    const csrf = app.dataset.csrf;

    let firstLoad = true;
    let selectedFile = null;
    let isLoadingMessages = false;
    let isUploading = false;
    let wasNearBottom = true;

    const renderedMessages = new Map();

    const CHUNK_SIZE = 1048576;
    const STORAGE_KEY = "pixelchat_pending_upload";

    const REACTION_EMOJIS = ["👍", "❤️", "😂", "😮", "😢", "🙏"];

    // =========================
    // SCROLL CONTROL
    // =========================

    function scrollToBottom() {
        requestAnimationFrame(() => {
            area.scrollTop = area.scrollHeight;
        });
    }

    area.addEventListener("scroll", () => {
        wasNearBottom =
            area.scrollHeight - area.scrollTop - area.clientHeight < 150;
    }, { passive: true });

    // =========================
    // FORMAT SIZE
    // =========================

    function formatSize(bytes) {
        if (bytes < 1024) return bytes + " B";
        if (bytes < 1048576) return (bytes / 1024).toFixed(1) + " KB";
        if (bytes < 1073741824) return (bytes / 1048576).toFixed(2) + " MB";
        return (bytes / 1073741824).toFixed(2) + " GB";
    }

    // =========================
    // FORMAT TIME
    // =========================

    function formatTime(dateString) {
        return new Date(dateString.replace(" ", "T")).toLocaleTimeString([], {
            hour: "2-digit",
            minute: "2-digit"
        });
    }

    // =========================
    // PENDING UPLOAD STORAGE
    // =========================

    function getSavedUpload() {
        try {
            return JSON.parse(
                localStorage.getItem(STORAGE_KEY) || "null"
            );
        } catch (error) {
            return null;
        }
    }

    function savePendingUpload(upload) {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(upload));
    }

    function clearPendingUpload() {
        localStorage.removeItem(STORAGE_KEY);
    }

    function matchesSavedFile(file, saved) {

        return saved &&
            saved.filename === file.name &&
            Number(saved.size) === file.size &&
            Number(saved.lastModified) === file.lastModified &&
            (!saved.role || saved.role === role);
    }

    // =========================
    // API POST HELPER
    // =========================

    async function postForm(url, values) {

        const formData = new FormData();

        Object.entries(values).forEach(([key, value]) => {
            formData.append(key, value);
        });

        formData.append("csrf_token", csrf);

        const response = await fetch(url, {
            method: "POST",
            headers: {
                "X-CSRF-Token": csrf
            },
            body: formData
        });

        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(data.error || "Request failed.");
        }

        return data;
    }

    // =========================
    // MESSAGE STATUS TICKS
    // =========================

    function renderMessageStatus(bubble, msg) {

        let statusElement = bubble.querySelector(".message-status");

        if (msg.sender_role !== role || msg.deleted_at) {
            if (statusElement) statusElement.remove();
            return;
        }

        if (!statusElement) {
            statusElement = document.createElement("span");
            statusElement.className = "message-status";
            bubble.appendChild(statusElement);
        }

        const status = msg.status || "sent";

        statusElement.className = "message-status";

        if (status === "read") {
            statusElement.textContent = "✓✓";
            statusElement.classList.add("status-read");
            statusElement.title = "Read";

        } else if (status === "delivered") {
            statusElement.textContent = "✓✓";
            statusElement.classList.add("status-delivered");
            statusElement.title = "Delivered";

        } else {
            statusElement.textContent = "✓";
            statusElement.classList.add("status-sent");
            statusElement.title = "Sent";
        }
    }

    // =========================
    // MARK MESSAGES AS READ
    // =========================

    async function markMessagesAsRead() {

        if (document.visibilityState !== "visible") return;

        try {
            await postForm("api/messages/read.php", {});
        } catch (error) {
            console.error("Read status update failed:", error);
        }
    }

    // =========================
    // MESSAGE REACTIONS
    // =========================

    function renderReactions(bubble, reactions) {

        let reactionBox = bubble.querySelector(".message-reactions");

        if (!Array.isArray(reactions) || reactions.length === 0) {
            if (reactionBox) reactionBox.remove();
            return;
        }

        if (!reactionBox) {
            reactionBox = document.createElement("div");
            reactionBox.className = "message-reactions";
            bubble.appendChild(reactionBox);
        }

        reactionBox.replaceChildren();

        reactions.forEach(reaction => {

            const pill = document.createElement("span");

            pill.className = "reaction-pill";
            pill.textContent = reaction.emoji;
            pill.title = reaction.role;

            if (reaction.role === role) {
                pill.classList.add("my-reaction");
            }

            reactionBox.appendChild(pill);
        });
    }

    // =========================
    // WHATSAPP STYLE TOOLBAR
    // =========================

    function createMessageActions(bubble, msg) {

        if (msg.deleted_at) {
            const oldToolbar = bubble.querySelector(".message-actions");
            if (oldToolbar) oldToolbar.remove();
            return;
        }

        if (bubble.querySelector(".message-actions")) return;

        const toolbar = document.createElement("div");
        toolbar.className = "message-actions";

        const reactionTrigger = document.createElement("button");

        reactionTrigger.type = "button";
        reactionTrigger.className = "toolbar-trigger";
        reactionTrigger.textContent = "☺";
        reactionTrigger.title = "React";

        const picker = document.createElement("div");

        picker.className = "reaction-picker";
        picker.hidden = true;

        const menuTrigger = document.createElement("button");

        menuTrigger.type = "button";
        menuTrigger.className = "toolbar-trigger";
        menuTrigger.textContent = "⋮";
        menuTrigger.title = "More options";

        const menu = document.createElement("div");

        menu.className = "message-menu";
        menu.hidden = true;

        REACTION_EMOJIS.forEach(emoji => {

            const button = document.createElement("button");

            button.type = "button";
            button.className = "reaction-option";
            button.textContent = emoji;

            button.addEventListener("click", async event => {

                event.stopPropagation();
                button.disabled = true;

                try {
                    await postForm("api/messages/react.php", {
                        message_id: msg.id,
                        emoji: emoji
                    });

                    picker.hidden = true;
                    await loadMessages();

                } catch (error) {
                    alert(error.message);
                } finally {
                    button.disabled = false;
                }
            });

            picker.appendChild(button);
        });

        reactionTrigger.addEventListener("click", event => {
            event.stopPropagation();
            picker.hidden = !picker.hidden;
            menu.hidden = true;
        });

        menuTrigger.addEventListener("click", event => {
            event.stopPropagation();
            menu.hidden = !menu.hidden;
            picker.hidden = true;
        });

        if (msg.sender_role === role) {

            const deleteButton = document.createElement("button");

            deleteButton.type = "button";
            deleteButton.className = "delete-message-btn";
            deleteButton.textContent = "Delete";

            deleteButton.addEventListener("click", async event => {

                event.stopPropagation();

                if (!confirm("Delete this message for everyone?")) return;

                deleteButton.disabled = true;

                try {
                    await postForm("api/messages/delete.php", {
                        message_id: msg.id
                    });

                    menu.hidden = true;
                    await loadMessages();

                } catch (error) {
                    alert(error.message);
                } finally {
                    deleteButton.disabled = false;
                }
            });

            menu.appendChild(deleteButton);
        }

        toolbar.appendChild(reactionTrigger);
        toolbar.appendChild(picker);
        toolbar.appendChild(menuTrigger);

        if (menu.childElementCount > 0) {
            toolbar.appendChild(menu);
        }

        bubble.appendChild(toolbar);
    }

    // =========================
    // RENDER MESSAGES
    // =========================

    function renderMessage(msg) {

        let bubble = renderedMessages.get(String(msg.id));

        if (!bubble) {

            const welcome = area.querySelector(".welcome-message");
            if (welcome) welcome.remove();

            bubble = document.createElement("div");

            bubble.className = `message-bubble ${
                msg.sender_role === role ? "own" : "other"
            }`;

            bubble.dataset.messageId = msg.id;

            const sender = document.createElement("small");

            sender.className = "message-sender";
            sender.textContent =
                msg.sender_role === "sender" ? "Sender" : "Receiver";

            const content = document.createElement("div");
            content.className = "message-content";

            const time = document.createElement("time");
            time.textContent = formatTime(msg.created_at);

            bubble.append(sender, content, time);

            area.appendChild(bubble);

            renderedMessages.set(String(msg.id), bubble);
        }

        const content = bubble.querySelector(".message-content");

        if (msg.deleted_at) {

            if (content.dataset.fileRenderKey !== "deleted") {

                content.replaceChildren();

                const deletedText = document.createElement("em");

                deletedText.className = "deleted-message";
                deletedText.textContent = "This message was deleted";

                content.appendChild(deletedText);

                content.dataset.fileRenderKey = "deleted";
            }

            renderReactions(bubble, []);
            renderMessageStatus(bubble, msg);
            createMessageActions(bubble, msg);

            return;
        }

        if (msg.message_type === "file") {

            const fileKey = `${msg.upload_status}:${msg.file_id || ""}`;

            if (content.dataset.fileRenderKey !== fileKey) {

                content.dataset.fileRenderKey = fileKey;
                content.replaceChildren();

                if (msg.upload_status !== "completed" || !msg.file_id) {

                    const pending = document.createElement("p");

                    pending.textContent = "File is uploading...";

                    content.appendChild(pending);

                } else {

                    const fileCard = document.createElement("div");

                    fileCard.className = "file-message";

                    const name = document.createElement("p");

                    name.className = "file-name";
                    name.textContent = "📎 " + msg.original_filename;

                    const size = document.createElement("small");

                    size.textContent = formatSize(Number(msg.file_size));

                    const previewUrl =
                        `api/preview.php?id=${encodeURIComponent(msg.file_id)}`;

                    if (msg.mime_type && msg.mime_type.startsWith("image/")) {

                        const image = document.createElement("img");

                        image.className = "chat-image";
                        image.alt = msg.original_filename;
                        image.loading = "eager";

                        image.addEventListener("load", () => {
                            if (wasNearBottom) scrollToBottom();
                        });

                        image.src = previewUrl;

                        fileCard.appendChild(image);

                    } else if (msg.mime_type && msg.mime_type.startsWith("video/")) {

                        const video = document.createElement("video");

                        video.controls = true;
                        video.preload = "metadata";
                        video.playsInline = true;
                        video.className = "chat-video";

                        video.addEventListener("loadedmetadata", () => {
                            if (wasNearBottom) scrollToBottom();
                        });

                        video.addEventListener("error", () => {
                            console.error("Video playback failed:", {
                                filename: msg.original_filename,
                                fileId: msg.file_id,
                                errorCode: video.error ? video.error.code : null
                            });
                        });

                        video.src =
                            `api/download.php?id=${encodeURIComponent(msg.file_id)}`;

                        fileCard.appendChild(video);
                    }

                    const download = document.createElement("a");

                    download.href =
                        `api/download.php?id=${encodeURIComponent(msg.file_id)}`;

                    download.textContent = "Download file ↓";
                    download.className = "file-download";
                    download.setAttribute("download", "");

                    fileCard.append(name, size, download);

                    content.appendChild(fileCard);
                }
            }

        } else {

            if (content.dataset.fileRenderKey !== "text") {
                content.textContent = msg.message || "";
                content.dataset.fileRenderKey = "text";
            }
        }

        renderReactions(bubble, msg.reactions);
        renderMessageStatus(bubble, msg);
        createMessageActions(bubble, msg);
    }

    // =========================
    // LOAD MESSAGES
    // =========================

    async function loadMessages() {

        if (isLoadingMessages) return;

        isLoadingMessages = true;

        const shouldScroll = firstLoad || wasNearBottom;

        try {

            const response = await fetch("api/messages/fetch.php?after=0");

            if (!response.ok) return;

            const data = await response.json();

            if (data.success) {

                data.messages.forEach(msg => renderMessage(msg));

                if (shouldScroll) scrollToBottom();

                firstLoad = false;

                await markMessagesAsRead();
            }

        } catch (error) {
            console.error("Message loading failed:", error);
        } finally {
            isLoadingMessages = false;
        }
    }

    // =========================
    // SEND TEXT MESSAGE
    // =========================

    async function sendMessage() {

        if (isUploading) return;

        if (selectedFile) {

            const file = selectedFile;
            selectedFile = null;

            await uploadFile(file);
            return;
        }

        const message = input.value.trim();

        if (!message) return;

        sendBtn.disabled = true;

        try {

            const response = await fetch("api/messages/send.php", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrf
                },
                body: JSON.stringify({ message })
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                alert(data.error || "Message could not be sent.");
                return;
            }

            input.value = "";

            await loadMessages();

        } catch (error) {
            alert("Server connection error.");
        } finally {
            sendBtn.disabled = false;
            input.focus();
        }
    }

    // =========================
    // UPLOAD PROGRESS
    // =========================

    function updateProgress(file, uploaded, total) {

        const percent = total > 0
            ? Math.min(100, Math.round((uploaded / total) * 100))
            : 0;

        progressBox.hidden = false;
        progressName.textContent = file.name;
        progressPercent.textContent = percent + "%";
        progressBar.style.width = percent + "%";

        progressStatus.textContent =
            `${formatSize(uploaded)} of ${formatSize(total)} uploaded`;
    }

    // =========================
    // CALCULATE UPLOADED BYTES
    // =========================

    function calculateUploadedBytes(uploadedSet, fileSize) {

        let uploadedBytes = 0;

        uploadedSet.forEach(index => {

            const start = index * CHUNK_SIZE;

            if (start < fileSize) {
                uploadedBytes += Math.min(CHUNK_SIZE, fileSize - start);
            }
        });

        return uploadedBytes;
    }

    // =========================
    // GET UPLOAD STATUS
    // =========================

    async function getUploadStatus(uploadId) {

        const response = await fetch(
            `api/uploads/status.php?upload_id=${encodeURIComponent(uploadId)}`,
            { cache: "no-store" }
        );

        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(data.error || "Could not check upload status.");
        }

        return data;
    }

    // =========================
    // RESTORE PENDING UPLOAD
    // =========================

    async function restorePendingUpload() {

        const saved = getSavedUpload();

        if (!saved || !saved.uploadId) return;

        progressBox.hidden = false;
        progressName.textContent = saved.filename || "Pending upload";
        progressPercent.textContent = "...";
        progressBar.style.width = "0%";
        progressStatus.textContent = "Checking previous upload...";

        if (saved.role && saved.role !== role) {

            progressStatus.textContent =
                "This pending upload belongs to the other chat role.";

            return;
        }

        try {

            const status = await getUploadStatus(saved.uploadId);

            if (status.upload_status === "completed") {

                clearPendingUpload();

                progressBox.hidden = true;

                await loadMessages();

                return;
            }

            if (status.upload_status !== "uploading") {

                progressStatus.textContent =
                    "This upload is no longer active.";

                return;
            }

            const uploadedSet = new Set(
                status.uploaded_chunks.map(Number)
            );

            const uploadedBytes = calculateUploadedBytes(
                uploadedSet,
                Number(status.file_size)
            );

            const fakeFile = {
                name: saved.filename
            };

            updateProgress(fakeFile, uploadedBytes, Number(status.file_size));

            progressStatus.textContent =
                "Upload paused. Select the same file again to resume.";

        } catch (error) {

            console.error("Pending upload recovery check failed:", error);

            progressStatus.textContent =
                "Could not check previous upload. Refresh or try again later.";
        }
    }

    // =========================
    // UPLOAD FILE
    // =========================

    async function uploadFile(file) {

        if (!file || file.size <= 0) {
            alert("Please select a valid file.");
            return;
        }

        if (isUploading) return;

        isUploading = true;

        attachBtn.disabled = true;
        fileInput.disabled = true;
        sendBtn.disabled = true;

        progressBox.hidden = false;
        progressName.textContent = file.name;
        progressPercent.textContent = "0%";
        progressBar.style.width = "0%";
        progressStatus.textContent = "Preparing upload...";

        let uploadId = null;
        let completed = false;

        try {

            let savedUpload = getSavedUpload();

            // RESUME EXISTING UPLOAD

            if (savedUpload) {

                if (!matchesSavedFile(file, savedUpload)) {

                    throw new Error(
                        "A previous upload is pending. Please select the same original file to resume it."
                    );
                }

                uploadId = savedUpload.uploadId;

                const savedStatus = await getUploadStatus(uploadId);

                if (savedStatus.upload_status === "completed") {

                    clearPendingUpload();

                    await loadMessages();

                    throw new Error(
                        "This file has already been uploaded successfully."
                    );
                }

                if (savedStatus.upload_status !== "uploading") {
                    throw new Error("This upload is no longer available.");
                }

            } else {

                // START NEW UPLOAD

                const initResponse = await fetch("api/uploads/init.php", {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        "X-CSRF-Token": csrf
                    },
                    body: JSON.stringify({
                        filename: file.name,
                        size: file.size
                    })
                });

                const initData = await initResponse.json();

                if (!initResponse.ok || !initData.success) {
                    throw new Error(
                        initData.error || "Could not start upload."
                    );
                }

                uploadId = initData.upload_id;

                savePendingUpload({
                    uploadId: uploadId,
                    filename: file.name,
                    size: file.size,
                    lastModified: file.lastModified,
                    role: role
                });
            }

            // CHECK EXISTING CHUNKS

            const status = await getUploadStatus(uploadId);

            if (Number(status.file_size) !== file.size) {
                throw new Error("Selected file size does not match.");
            }

            const uploadedSet = new Set(
                status.uploaded_chunks.map(Number)
            );

            const totalChunks = Number(status.total_chunks);

            let uploadedBytes = calculateUploadedBytes(
                uploadedSet,
                file.size
            );

            updateProgress(file, uploadedBytes, file.size);

            // UPLOAD ONLY MISSING CHUNKS

            for (let index = 0; index < totalChunks; index++) {

                if (uploadedSet.has(index)) continue;

                const start = index * CHUNK_SIZE;
                const end = Math.min(start + CHUNK_SIZE, file.size);

                const chunk = file.slice(start, end);

                const formData = new FormData();

                formData.append("upload_id", uploadId);
                formData.append("chunk_index", index);
                formData.append("chunk", chunk, "chunk.part");

                let response;
                let data;

                try {

                    response = await fetch("api/uploads/chunk.php", {
                        method: "POST",
                        headers: {
                            "X-CSRF-Token": csrf
                        },
                        body: formData
                    });

                    data = await response.json();

                } catch (error) {

                    throw new Error(
                        "Connection interrupted. Select the same file again to resume."
                    );
                }

                if (!response.ok || !data.success) {

                    if (response.status === 409) {

                        uploadedSet.add(index);

                        uploadedBytes = calculateUploadedBytes(
                            uploadedSet,
                            file.size
                        );

                        updateProgress(file, uploadedBytes, file.size);

                        continue;
                    }

                    throw new Error(
                        data.error || `Chunk ${index + 1} failed.`
                    );
                }

                uploadedSet.add(index);

                uploadedBytes = calculateUploadedBytes(
                    uploadedSet,
                    file.size
                );

                updateProgress(file, uploadedBytes, file.size);
            }

            // FINALIZE FILE

            progressStatus.textContent = "Finalizing file...";

            const completeResponse = await fetch(
                "api/uploads/complete.php",
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        "X-CSRF-Token": csrf
                    },
                    body: JSON.stringify({
                        upload_id: uploadId
                    })
                }
            );

            const completeData = await completeResponse.json();

            if (!completeResponse.ok || !completeData.success) {
                throw new Error(
                    completeData.error || "Could not finalize upload."
                );
            }

            completed = true;

            clearPendingUpload();

            updateProgress(file, file.size, file.size);

            progressStatus.textContent =
                "Upload completed successfully!";

            fileInput.value = "";
            selectedFile = null;

            await loadMessages();

        } catch (error) {

            progressStatus.textContent = error.message;

            console.error("Upload error:", error);

            alert(error.message);

        } finally {

            isUploading = false;

            attachBtn.disabled = false;
            fileInput.disabled = false;
            sendBtn.disabled = false;

            if (completed) {

                setTimeout(() => {
                    progressBox.hidden = true;
                }, 4000);
            }
        }
    }

    // =========================
    // BUTTON EVENTS
    // =========================

    sendBtn.addEventListener("click", sendMessage);

    input.addEventListener("keydown", event => {

        if (event.key === "Enter" && !event.shiftKey) {
            event.preventDefault();
            sendMessage();
        }
    });

    attachBtn.addEventListener("click", () => {
        fileInput.click();
    });

    // =========================
    // FILE SELECTION
    // =========================

    fileInput.addEventListener("change", async () => {

        const file = fileInput.files[0];

        if (!file) return;

        const saved = getSavedUpload();

        if (saved) {

            if (!matchesSavedFile(file, saved)) {

                selectedFile = null;
                fileInput.value = "";

                progressBox.hidden = false;
                progressName.textContent = saved.filename;
                progressStatus.textContent =
                    "Please select the same original file to resume.";

                alert(
                    "A previous upload is pending. Select the same original file first."
                );

                return;
            }

            selectedFile = file;

            try {

                const status = await getUploadStatus(saved.uploadId);

                if (status.upload_status === "completed") {

                    clearPendingUpload();
                    selectedFile = null;
                    fileInput.value = "";

                    await loadMessages();

                    progressStatus.textContent =
                        "This file has already been uploaded.";

                    return;
                }

                if (status.upload_status !== "uploading") {
                    throw new Error("This upload is no longer active.");
                }

                const uploadedSet = new Set(
                    status.uploaded_chunks.map(Number)
                );

                const uploadedBytes = calculateUploadedBytes(
                    uploadedSet,
                    file.size
                );

                updateProgress(file, uploadedBytes, file.size);

                progressStatus.textContent =
                    "Ready to resume. Press Send to continue.";

            } catch (error) {

                selectedFile = null;

                progressStatus.textContent = error.message;

                alert(error.message);
            }

        } else {

            selectedFile = file;

            progressBox.hidden = false;
            progressName.textContent = file.name;
            progressPercent.textContent = "100%";
            progressBar.style.width = "100%";

            progressStatus.textContent =
                `${formatSize(file.size)} — Ready to send`;
        }
    });

    // =========================
    // START CHAT
    // =========================

    loadMessages();

    restorePendingUpload();

    setInterval(() => {
        loadMessages();
    }, 2000);

    document.addEventListener("visibilitychange", () => {

        if (document.visibilityState === "visible") {
            loadMessages();
        }
    });

});
