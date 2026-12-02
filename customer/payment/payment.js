(function () {
  "use strict";
  const CTX_KEY = "pdr_verified_booking";
  const $ = (id) => document.getElementById(id);
  const peso = (n) => "₱" + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  function getCtx() {
    try { return JSON.parse(sessionStorage.getItem(CTX_KEY) || "null"); } catch (e) { return null; }
  }
  function getParam(name) { return new URLSearchParams(location.search).get(name); }
  function showError(msg) {
    $("stateLoading").hidden = true;
    $("stateError").hidden = false;
    $("stateError").textContent = msg;
  }

  async function postJson(url, body) {
    const res = await fetch(url, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => ({}));
    return { res, data };
  }

  // Display-only mirror of pdrGcashAmounts() in lib/GcashPayment.php. The
  // server recomputes the payable amount, so this never decides what is charged.
  function computeAmounts(total, paid, depositAmount) {
    let dep = Number(depositAmount);
    if (!Number.isFinite(dep) || dep <= 0) dep = 2000;
    const bal = Math.round((Number(total || 0) - Number(paid || 0)) * 100) / 100;
    if (bal <= 0) return { balance: 0, deposit: 0, full: 0 };
    const deposit = Math.min(bal, Math.round(dep * 100) / 100);
    return { balance: bal, deposit: Math.round(deposit * 100) / 100, full: bal };
  }

  function reasonMessage(data) {
    const reason = (data && data.reason) || "";
    switch (reason) {
      case "INVALID":
        return (data && data.field === "reference")
          ? "Enter a valid GCash reference number (6–32 letters and digits)."
          : "Please check the payment details and try again.";
      case "NOT_FOUND":
        return "Booking could not be verified. Please check your Reservation ID and PIN on the Booking Status page.";
      case "NOT_CONFIRMED":
        return "Payment becomes available once Pio De Roda staff confirm your reservation.";
      case "ALREADY_PAID":
        return "This booking is fully paid. Thank you!";
      case "PENDING_REVIEW":
        return "Your payment proof is already waiting for staff verification.";
      case "DUPLICATE_REFERENCE":
        return "That GCash reference number has already been submitted. Check the number and try a different one.";
      case "DEPOSIT_NOT_ALLOWED":
        return "The deposit option is no longer available because a payment has already been recorded. Please pay the full balance.";
      case "DEPOSIT_REQUIRED":
        return "A non-refundable deposit is required as your first payment. Please pay the deposit first.";
      case "INVALID_FILE":
        return "Please upload a JPEG, PNG, or WebP image of your receipt.";
      case "FILE_TOO_LARGE":
        return "The receipt image is too large. Please upload a file under 5 MB.";
      case "TOO_MANY_ATTEMPTS":
        return "Too many attempts. Please wait a few minutes and try again.";
      case "SECURITY_MIGRATION_REQUIRED":
        return "Payment is temporarily unavailable. Please contact the restaurant.";
      case "SERVER_ERROR":
        return "Something went wrong on our side. Please try again.";
      default:
        return "Your payment proof could not be submitted. Please try again.";
    }
  }

  // Nav behavior is handled by ../nav.js (shared across customer pages).

  async function init() {
    const idParam = getParam("id");
    const ctx = getCtx();
    const reservationId = (ctx && ctx.id) || idParam;
    const bookingPin = ctx && ctx.pin;

    if (!reservationId || !bookingPin) {
      $("stateLoading").hidden = true;
      $("stateError").hidden = false;
      $("stateError").innerHTML = 'Please verify your booking first. <a href="../booking-status.html?id=' + encodeURIComponent(reservationId || "") + '">Go to Booking Status</a>.';
      return;
    }
    $("backLink").href = "../booking-status.html?id=" + encodeURIComponent(reservationId);

    const { res, data } = await postJson("../../api/payments/status.php", { reservationId, bookingPin });
    if (!res.ok || !data.ok) {
      if (data && data.reason === "NOT_FOUND") {
        sessionStorage.removeItem(CTX_KEY);
        showError("Booking could not be verified. Please check your Reservation ID and PIN on the Booking Status page.");
      } else {
        showError("Could not load payment details. Please try again.");
      }
      return;
    }

    const r = data.reservation || {};
    $("rId").textContent = r.reservationId || "—";
    $("rStatus").textContent = r.status || "—";
    $("rTotal").textContent = peso(r.estimatedTotal);
    $("rPaid").textContent = peso(r.amountPaid);
    $("rBalance").textContent = peso(r.balance);
    $("rPayStatus").textContent = r.paymentStatus || "—";

    $("stateLoading").hidden = true;
    $("payBody").hidden = false;

    if ((r.status || "") !== "Confirmed") {
      $("payDone").hidden = false;
      $("payDone").textContent = "Payment becomes available once Pio De Roda staff confirm your reservation. Current status: " + (r.status || "Unknown") + ".";
      return;
    }
    if ((r.balance || 0) <= 0) {
      $("payDone").hidden = false;
      $("payDone").textContent = "This booking is fully paid. Thank you!";
      return;
    }

    const gcash = data.gcash || {};
    const depositAmount = Number(data.depositAmount || 2000);
    const money = computeAmounts(r.estimatedTotal, r.amountPaid, depositAmount);

    const qrAvailable = !!gcash.qrImageAvailable && !!gcash.qrImage;
    if (qrAvailable) {
      $("gcashQr").src = "../../" + gcash.qrImage;
    } else {
      // Never show a broken image: hide the QR block and the form instead.
      $("gcashQrBlock").hidden = true;
      $("qrMissing").hidden = false;
      $("payForm").hidden = true;
    }

    $("gcashName").textContent = gcash.accountName || "";
    $("gcashNumber").textContent = gcash.accountNumber || "";
    if (!gcash.accountName && !gcash.accountNumber) {
      $("gcashAccount").hidden = true;
    }

    if (gcash.demoMode) {
      $("demoBanner").hidden = false;
    }

    $("fullAmt").textContent = "(" + peso(money.full) + ")";
    $("depAmt").textContent = "(" + peso(money.deposit) + ")";

    const hasPriorPayment = (r.amountPaid || 0) > 0;
    if (!hasPriorPayment) {
      // Required first payment: fixed non-refundable deposit.
      $("fullChoice").hidden = true;
      $("depositChoice").hidden = false;
      const depRadio = document.querySelector('input[name="paymentType"][value="deposit"]');
      if (depRadio) depRadio.checked = true;
    } else {
      $("depositChoice").hidden = true;
      $("fullChoice").hidden = false;
      const fullRadio = document.querySelector('input[name="paymentType"][value="full"]');
      if (fullRadio) fullRadio.checked = true;
    }

    const updateAmount = () => {
      const checked = document.querySelector('input[name="paymentType"]:checked');
      const type = checked ? checked.value : "full";
      $("payAmount").textContent = peso(type === "deposit" ? money.deposit : money.full);
    };
    $("payForm").addEventListener("change", (ev) => {
      if (ev.target && ev.target.name === "paymentType") updateAmount();
    });
    updateAmount();

    const proofInput = $("proof");
    const proofName = $("proofName");
    if (proofInput && proofName) {
      proofInput.addEventListener("change", () => {
        const f = proofInput.files && proofInput.files[0];
        proofName.textContent = f ? f.name : "No file chosen";
        proofName.classList.toggle("has-file", !!f);
      });
    }

    if (data.pendingReview) {
      $("payAction").hidden = true;
      $("payWaiting").hidden = false;
      return;
    }

    const latest = data.latestPayment;
    if (latest && latest.status === "Rejected") {
      const reason = String(latest.rejectionReason || "").trim();
      $("payRejected").hidden = false;
      $("payRejected").textContent = "Your previous GCash payment proof was rejected" +
        (reason ? ": " + reason : ".") +
        " You can submit a new proof below.";
    }

    if (!qrAvailable) {
      $("payAction").hidden = false;
      return;
    }

    $("payAction").hidden = false;

    $("payForm").addEventListener("submit", async (ev) => {
      ev.preventDefault();
      const btn = $("payBtn");
      btn.disabled = true;
      btn.textContent = "Submitting…";
      $("stateError").hidden = true;

      try {
        const fd = new FormData($("payForm"));
        fd.append("reservationId", reservationId);
        fd.append("bookingPin", bookingPin);
        const out = await fetch("../../api/payments/submit_proof.php", { method: "POST", body: fd });
        const body = await out.json().catch(() => ({}));

        if (out.ok && body.ok) {
          $("payAction").hidden = true;
          $("payRejected").hidden = true;
          $("payWaiting").hidden = false;
          return;
        }

        if (body.reason === "PENDING_REVIEW") {
          $("payAction").hidden = true;
          $("payRejected").hidden = true;
          $("payWaiting").hidden = false;
          return;
        }

        showError(reasonMessage(body));
      } catch (e) {
        showError("Network error. Please check your connection and try again.");
      }

      btn.disabled = false;
      btn.textContent = "Submit payment proof";
    });
  }

  document.addEventListener("DOMContentLoaded", init);
})();
