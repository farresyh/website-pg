const token = document.getElementById("token");
const out = document.getElementById("status");

document.getElementById("save").addEventListener("click", async () => {
  await chrome.storage.local.set({ token: token.value.trim() });
  token.value = "";
  out.textContent = "Saved. The extension checks in within 30 seconds.";
});

async function show() {
  const { status } = await chrome.storage.local.get("status");
  if (status) out.textContent = JSON.stringify(status, null, 2);
}

show();
setInterval(show, 5000);
