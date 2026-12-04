import { useState, type ComponentProps } from "react";
import { Eye, EyeOff } from "lucide-react";
import { Input } from "@/components/ui/input";
import { cn } from "@/lib/utils";

type Props = Omit<ComponentProps<typeof Input>, "type" | "ref"> & { fieldLabel: string };

export const AdminPasswordInput = ({ fieldLabel, id, className, disabled, ...props }: Props) => {
  const [visible, setVisible] = useState(false);
  const EyeIcon = visible ? EyeOff : Eye;

  return (
    <div className="relative">
      <Input {...props} id={id} type={visible ? "text" : "password"} disabled={disabled} className={cn("pr-12", className)} />
      <button
        type="button"
        aria-label={`${visible ? "Hide" : "Show"} ${fieldLabel.toLowerCase()}`}
        aria-controls={id}
        disabled={disabled}
        onClick={() => setVisible(!visible)}
        className="absolute right-1 top-1/2 inline-flex h-8 w-9 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
      >
        <EyeIcon className="h-4 w-4" aria-hidden="true" />
      </button>
    </div>
  );
};
