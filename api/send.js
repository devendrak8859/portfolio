const nodemailer = require('nodemailer');

const TO_EMAIL = process.env.CONTACT_TO_EMAIL || 'dev799224@gmail.com';
const FROM_NAME = process.env.FROM_NAME || 'Portfolio Contact Form';

const clean = (value, max = 500) =>
  String(value || '')
    .replace(/[\r\n]+/g, ' ')
    .trim()
    .slice(0, max);

const escapeHtml = (value) =>
  String(value || '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');

module.exports = async (req, res) => {
  res.setHeader('Content-Type', 'application/json');

  if (req.method !== 'POST') {
    return res.status(405).json({ error: 'Method not allowed' });
  }

  const { name, email, subject, message, website } = req.body || {};

  // Honeypot: bots fill hidden "website" field, humans never see it.
  if (website) {
    return res.status(200).json({ ok: true });
  }

  const cleanName = clean(name, 100);
  const cleanEmail = clean(email, 200);
  const cleanSubject = clean(subject, 200);
  const cleanMessage = String(message || '').trim().slice(0, 5000);

  if (!cleanName || cleanName.length < 2) {
    return res.status(400).json({ error: 'Please enter your name (at least 2 characters).' });
  }
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(cleanEmail)) {
    return res.status(400).json({ error: 'Please enter a valid email address.' });
  }
  if (!cleanSubject || cleanSubject.length < 3) {
    return res.status(400).json({ error: 'Please enter a subject (at least 3 characters).' });
  }
  if (!cleanMessage || cleanMessage.length < 10) {
    return res.status(400).json({ error: 'Please enter a message (at least 10 characters).' });
  }

  if (!process.env.GMAIL_USER || !process.env.GMAIL_APP_PASSWORD) {
    return res.status(500).json({ error: 'Email service is not configured.' });
  }

  try {
    const transporter = nodemailer.createTransport({
      service: 'gmail',
      auth: {
        user: process.env.GMAIL_USER,
        pass: process.env.GMAIL_APP_PASSWORD,
      },
    });

    await transporter.sendMail({
      from: `"${FROM_NAME}" <${process.env.GMAIL_USER}>`,
      replyTo: `"${escapeHtml(cleanName)}" <${cleanEmail}>`,
      to: TO_EMAIL,
      subject: `[Portfolio] ${cleanSubject}`,
      text: [
        `Name: ${cleanName}`,
        `Email: ${cleanEmail}`,
        `Subject: ${cleanSubject}`,
        '',
        'Message:',
        cleanMessage,
      ].join('\n'),
      html: `
        <div style="font-family:Arial,sans-serif;max-width:600px;">
          <h2 style="color:#8b5cf6;">New Portfolio Message</h2>
          <table style="border-collapse:collapse;width:100%;">
            <tr><td style="padding:8px;border:1px solid #ddd;font-weight:bold;width:120px;">Name</td><td style="padding:8px;border:1px solid #ddd;">${escapeHtml(cleanName)}</td></tr>
            <tr><td style="padding:8px;border:1px solid #ddd;font-weight:bold;">Email</td><td style="padding:8px;border:1px solid #ddd;"><a href="mailto:${escapeHtml(cleanEmail)}">${escapeHtml(cleanEmail)}</a></td></tr>
            <tr><td style="padding:8px;border:1px solid #ddd;font-weight:bold;">Subject</td><td style="padding:8px;border:1px solid #ddd;">${escapeHtml(cleanSubject)}</td></tr>
          </table>
          <h3 style="margin-top:20px;">Message</h3>
          <p style="white-space:pre-wrap;background:#f5f5f5;padding:15px;border-radius:8px;">${escapeHtml(cleanMessage)}</p>
        </div>`,
    });

    return res.status(200).json({ ok: true });
  } catch (err) {
    console.error('Email send failed:', err);
    return res.status(500).json({ error: 'Failed to send message. Please try again later.' });
  }
};
