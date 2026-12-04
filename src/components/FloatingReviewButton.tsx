import { useState, type FormEvent } from "react";
import { MessageSquare, Star } from "lucide-react";
import { Dialog, DialogContent, DialogDescription, DialogTitle, DialogTrigger } from "@/components/ui/dialog";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Label } from "@/components/ui/label";
import { supabase } from "@/integrations/supabase/client";
import { toast } from "sonner";
import { cn } from "@/lib/utils";

const sb = supabase as any;

export const FloatingReviewButton = () => {
  const [open, setOpen] = useState(false);
  const [rating, setRating] = useState(5);
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [quote, setQuote] = useState("");
  const [submitting, setSubmitting] = useState(false);

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (submitting) return;

    if (!name.trim() || !quote.trim()) {
      toast.error("Enter your name and review.");
      return;
    }

    setSubmitting(true);
    try {
      const { error } = await sb.from("testimonials").insert({
        name: name.trim(), email: email.trim() || null, quote: quote.trim(), rating, active: false,
      });
      if (error) {
        toast.error(error.code === "42P01" || error.message.includes('column "rating"')
          ? "Reviews are temporarily unavailable."
          : error.message);
        return;
      }
      toast.success("Review submitted. Thank you.");
      setOpen(false);
      setName("");
      setEmail("");
      setQuote("");
      setRating(5);
    } catch {
      toast.error("Could not submit your review. Try again.");
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!submitting) setOpen(next); }}>
      <DialogTrigger asChild>
        <Button type="button" variant={null} className="fixed bottom-5 right-5 z-40 h-11 rounded-lg border border-border bg-background px-3.5 text-foreground shadow-sm hover:bg-muted sm:bottom-6 sm:right-6">
          <MessageSquare className="h-4 w-4" aria-hidden="true" />
          Leave a review
        </Button>
      </DialogTrigger>
      <DialogContent className="max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-md gap-5 overflow-y-auto rounded-xl border-border bg-background p-5 shadow-xl sm:rounded-xl sm:p-6 [&>button[data-state=open]]:bg-transparent">
        <div className="pr-6">
          <DialogTitle className="text-xl leading-7">Leave a review</DialogTitle>
          <DialogDescription className="sr-only">Select a rating and share your experience with Aslenix.</DialogDescription>
        </div>

        <form onSubmit={submit} className="space-y-4" aria-busy={submitting}>
          <fieldset disabled={submitting} className="space-y-2">
            <legend className="text-sm font-medium">Rating</legend>
            <div className="flex flex-wrap items-center gap-1">
              {[1, 2, 3, 4, 5].map((star) => (
                <label key={star} className="cursor-pointer">
                  <input
                    className="peer sr-only"
                    type="radio"
                    name="rating"
                    value={star}
                    checked={rating === star}
                    onChange={() => setRating(star)}
                  />
                  <span className="sr-only">{star} {star === 1 ? "star" : "stars"}</span>
                  <span className="flex h-9 w-9 items-center justify-center rounded-md hover:bg-muted peer-focus-visible:ring-2 peer-focus-visible:ring-ring" aria-hidden="true">
                    <Star
                      className={cn("h-5 w-5", star <= rating ? "fill-amber-500/30 text-amber-700 dark:text-amber-400" : "text-muted-foreground")}
                    />
                  </span>
                </label>
              ))}
              <span className="ml-1 text-sm tabular-nums text-muted-foreground" aria-hidden="true">{rating} / 5</span>
            </div>
          </fieldset>

          <div className="space-y-1.5">
            <Label htmlFor="review-name">Full name</Label>
            <Input id="review-name" name="name" autoComplete="name" value={name} onChange={(event) => setName(event.target.value)} required disabled={submitting} />
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="review-email">Email <span className="font-normal text-muted-foreground">(optional)</span></Label>
            <Input id="review-email" name="email" type="email" autoComplete="email" value={email} onChange={(event) => setEmail(event.target.value)} disabled={submitting} />
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="review-quote">Your review</Label>
            <Textarea id="review-quote" name="review" rows={4} value={quote} onChange={(event) => setQuote(event.target.value)} required disabled={submitting} className="resize-y" />
          </div>

          <div className="flex flex-wrap justify-end gap-2 border-t border-border pt-4">
            <Button type="button" variant="ghost" className="rounded-md" onClick={() => setOpen(false)} disabled={submitting}>Cancel</Button>
            <Button type="submit" variant={null} className="rounded-md bg-foreground text-background hover:bg-foreground/90" disabled={submitting}>
              {submitting ? "Submitting…" : "Submit review"}
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
};
