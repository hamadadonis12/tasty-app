# Messages between customer and driver

Beside the in-app call, the customer and the driver can write to each other
during a delivery (package "After ordering", item 4). No phone number is ever
shown or exchanged.

## What people see

| Who | Where | What happens |
| --- | --- | --- |
| Customer | Tracking screen, the speech-bubble button beside the call button | Opens the chat. A red number shows the driver's unread messages. After delivery a "Messages with your driver" button stays for 30 minutes. |
| Driver | Delivery sheet, **Message** beside Call and Help | Opens the chat, with the customer's unread messages counted on the button. |
| Either | In the chat | The other person's first name, "typing…", messages with the time, one tick when sent and two when read, ready-made messages to tap (driver: "On my way", "I'm outside", "I can't find the address", "Waiting for your order at the restaurant"; customer: "Leave it at the door", "I'm coming", "Please wait a moment", "I'm outside"). A line says phone numbers and emails are hidden. |
| Either, app closed | Phone notification | "Message from Patrick" with the text (numbers already hidden); tapping it opens the order. |
| Support | Console, order page, **Chat between customer and driver** | Type why you are reading it, then **Read the chat**. Each reading goes to the audit log with that reason. |

Customer texts are in French and English; the driver app's Lingala falls back
to French.

## The rules (all decided by the server)

- Only the order's customer and the driver carrying it. A driver the order
  was taken away from no longer sees it; anyone else gets "not found".
- Only while the delivery is under way and up to **30 minutes** after it was
  delivered or cancelled (`CHAT` config: `chat.window_minutes_after`).
- Phone numbers and email addresses typed into a message are replaced with
  `•••` before the message is stored; the message is marked so both sides see
  why.
- Messages are stored encrypted and **deleted after 30 days**
  (`chat:prune`, daily at 03:20 UTC; `chat.retention_days`).
- At most 300 messages per delivery, 500 characters each.
- The switch is the `order-chat` feature (console > Features, or
  `FEATURE_ORDER_CHAT_PERCENT`). Off: no chat button anywhere, the routes
  answer "not found".

## How a message travels

1. The app sends it to the API (`POST customer/orders/{order}/chat` or
   `driver/delivery/{delivery}/chat`) with its own id, so a resend after a lost
   answer is kept once.
2. The API stores it, then tells the other side on its private live-update
   channel (`chat.message`, ids only) and sends a push for a closed app.
3. The other app reads the new messages from the API. A phone whose socket is
   down still gets them: an open chat checks every 10 seconds, and the order
   or delivery carries the unread count (`chat.available`, `chat.unread`).
4. Opening the chat marks the other side's messages read (`chat.read` tells
   the sender, who sees two ticks). "Typing" is a socket signal only.
