using System;
using System.Collections.Generic;
using System.Security.AccessControl;

namespace Sokna.Windows.Qa
{
    // Candidate transformation: never accesses or changes a filesystem path.
    // Unknown ACE types and explicit writers fail closed.
    public static class MaintenanceStateAclFilter
    {
        // Windows exposes a normalized rule collection which may merge or
        // split ACEs. Compare effective write-right coverage by principal,
        // never the number of entries. Expand generic file rights explicitly.
        private static uint ExpandFileRights(uint mask)
        {
            uint result = mask & 0x0FFFFFFFu;
            if ((mask & 0x80000000u) != 0) result |= 0x00120089u; // FILE_GENERIC_READ
            if ((mask & 0x40000000u) != 0) result |= 0x00120116u; // FILE_GENERIC_WRITE
            if ((mask & 0x20000000u) != 0) result |= 0x001200A0u; // FILE_GENERIC_EXECUTE
            if ((mask & 0x10000000u) != 0) result |= 0x001F01FFu; // FILE_ALL_ACCESS
            return result;
        }
        private static void AddRights(Dictionary<string,uint> rights, string sid, uint mask)
        {
            uint old;
            rights.TryGetValue(sid, out old);
            rights[sid] = old | mask;
        }
        public static byte[] RemoveInheritedWriters(byte[] input, string[] trusted, int writeRights,
            FileSystemAccessRule[] normalizedWriters)
        {
            var allowed = new HashSet<string>(trusted, StringComparer.Ordinal);
            var known = new HashSet<string>(new[] { "S-1-5-32-545", "S-1-5-11", "S-1-3-0" }, StringComparer.Ordinal);
            var raw = new RawSecurityDescriptor(input, 0);
            var original = raw.DiscretionaryAcl;
            if (original == null) throw new InvalidOperationException("STATE_ACL_NULL_DACL_REFUSED");
            var filtered = new RawAcl(original.Revision, original.Count);
            uint mask = unchecked((uint)writeRights);
            var expected = new Dictionary<string,uint>(StringComparer.Ordinal);
            var removedRights = new Dictionary<string,uint>(StringComparer.Ordinal);
            foreach (var rule in normalizedWriters)
            {
                string sid = rule.IdentityReference.Value;
                uint rights = ExpandFileRights(unchecked((uint)rule.FileSystemRights)) & mask;
                if (rule.AccessControlType != AccessControlType.Allow || !rule.IsInherited ||
                    allowed.Contains(sid) || !known.Contains(sid) || rights == 0)
                    throw new InvalidOperationException("STATE_ACL_NORMALIZED_WRITER_UNQUALIFIED");
                AddRights(expected, sid, rights);
            }
            int removed = 0;
            for (int i = 0; i < original.Count; i++)
            {
                var ace = original[i] as CommonAce;
                if (ace == null || ace.IsCallback ||
                    (ace.AceQualifier != AceQualifier.AccessAllowed && ace.AceQualifier != AceQualifier.AccessDenied))
                    throw new InvalidOperationException("STATE_ACL_UNSUPPORTED_ACE");
                uint rights = ExpandFileRights(unchecked((uint)ace.AccessMask)) & mask;
                if (ace.AceQualifier == AceQualifier.AccessAllowed &&
                    !allowed.Contains(ace.SecurityIdentifier.Value) && rights != 0)
                {
                    if ((ace.AceFlags & AceFlags.Inherited) == 0 || !known.Contains(ace.SecurityIdentifier.Value))
                        throw new InvalidOperationException("STATE_ACL_RAW_WRITER_UNQUALIFIED");
                    AddRights(removedRights, ace.SecurityIdentifier.Value, rights);
                    removed++;
                    continue;
                }
                var bytes = new byte[ace.BinaryLength];
                ace.GetBinaryForm(bytes, 0);
                var copy = GenericAce.CreateFromBinaryForm(bytes, 0);
                copy.AceFlags &= ~AceFlags.Inherited;
                filtered.InsertAce(filtered.Count, copy);
            }
            if (removed <= 0)
                throw new InvalidOperationException("STATE_ACL_RAW_WRITER_MISSING");
            // Each normalized writer and its rights must be fully represented
            // by raw inherited writer ACEs. Raw-only generic write bits may be
            // absent in the normalized projection; they are still subject
            // to exactly the same inherited/known-principal admission.
            foreach (var entry in expected)
            {
                uint actual;
                if (!removedRights.TryGetValue(entry.Key, out actual) || (actual & entry.Value) != entry.Value)
                    throw new InvalidOperationException("STATE_ACL_NORMALIZED_WRITER_COVERAGE_MISMATCH");
            }
            // Independent raw postcondition: no remaining untrusted write,
            // including generic write/all, even if .NET hides these bits.
            for (int i = 0; i < filtered.Count; i++)
            {
                var ace = (CommonAce)filtered[i];
                if (ace.AceQualifier == AceQualifier.AccessAllowed && !allowed.Contains(ace.SecurityIdentifier.Value) &&
                    (ExpandFileRights(unchecked((uint)ace.AccessMask)) & mask) != 0)
                    throw new InvalidOperationException("STATE_ACL_RAW_CANDIDATE_WRITER");
            }
            Console.WriteLine("STATE_ACL_WRITER_COVERAGE_OK normalized=" + normalizedWriters.Length + " raw=" + removed);
            raw.DiscretionaryAcl = filtered;
            raw.SetFlags(raw.ControlFlags | ControlFlags.DiscretionaryAclProtected);
            var output = new byte[raw.BinaryLength];
            raw.GetBinaryForm(output, 0);
            return output;
        }
    }
}
