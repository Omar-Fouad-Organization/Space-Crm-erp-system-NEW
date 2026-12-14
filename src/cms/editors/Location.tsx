import { venueMap } from '@/cms/venueMap';
// ERP-local presentation, capability controls, scoped API, and isolated previews; no website providers/CSS.
import { useEffect, useState } from "react";
import {CmsEditorFrame as AdminLayout} from "@/cms/context";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";

import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import {useCmsClient,useCmsEditor,Button,CmsHtmlPreview} from "@/cms/context";
import {useAuth} from "@/contexts/AuthContext";
import { useToast } from "@/hooks/use-toast";
import { MapPin, Save, Info, Map } from "lucide-react";
import { Alert, AlertDescription } from "@/components/ui/alert";

const AdminLocation = () => {
  const api=useCmsClient(); const {confirmDelete}=useCmsEditor(); const {can:canPermission}=useAuth();
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const { toast } = useToast();

  const [settings, setSettings] = useState({
    event_location: "",
    contact_address: "",
    map_latitude: "",
    map_longitude: "",
    map_zoom: "15",
    map_marker_title: "",
    map_embed_url: "",
  });

  useEffect(() => {
    loadSettings();
  }, []);

  const loadSettings = async () => {
    setLoading(true);
    const { data, error } = await api
      .from("site_settings")
      .select("setting_key, setting_value")
      .in("setting_key", [
        "event_location",
        "contact_address",
        "map_latitude",
        "map_longitude",
        "map_zoom",
        "map_marker_title",
        "map_embed_url",
      ]);

    if (error) {
      toast({
        title: "Error loading settings",
        description: error.message,
        variant: "destructive",
      });
    } else if (data) {
      const settingsObj: any = {};
      data.forEach((item) => {
        settingsObj[item.setting_key] = item.setting_value || "";
      });
      setSettings((prev) => ({ ...prev, ...settingsObj }));
    }
    setLoading(false);
  };

  const handleSave = async () => {
    const customMap = settings.map_embed_url.trim();
    if (customMap && !venueMap(key => key === 'map_embed_url' ? customMap : '')) {
      toast({title: 'Use a valid HTTPS Google Maps embed URL', variant: 'destructive'});
      return;
    }
    if ((settings.map_latitude || settings.map_longitude) && !fromCoordinates) {
      toast({title: 'Enter both latitude and longitude within their valid ranges', variant: 'destructive'});
      return;
    }
    setSaving(true);
    try {
      const updates = Object.entries(settings).map(([key, value]) => ({
        setting_key: key,
        setting_value: value,
      }));

      for (const update of updates) {
        const { error } = await api
          .from("site_settings")
          .upsert(
            {
              setting_key: update.setting_key,
              setting_value: update.setting_value,
              setting_type: "text",
              category: "location",
              description: getSettingDescription(update.setting_key),
            },
            { onConflict: "setting_key" }
          );

        if (error) throw error;
      }

      toast({
        title: "Success",
        description: "Location settings saved successfully",
      });
    } catch (error: any) {
      toast({
        title: "Error saving settings",
        description: error.message,
        variant: "destructive",
      });
    } finally {
      setSaving(false);
    }
  };

  const getSettingDescription = (key: string) => {
    const descriptions: { [key: string]: string } = {
      event_location: "Event Location Name",
      contact_address: "Contact Address",
      map_latitude: "Map Latitude",
      map_longitude: "Map Longitude",
      map_zoom: "Map Zoom Level",
      map_marker_title: "Map Marker Title",
      map_embed_url: "Map Embed URL",
    };
    return descriptions[key] || key;
  };

  const preview = venueMap((key) => settings[key as keyof typeof settings] || '');
  const fromCoordinates = venueMap((key) => key === 'map_embed_url' ? '' : settings[key as keyof typeof settings] || '');
  const generateGoogleMapsEmbed = () => {
    if (fromCoordinates) setSettings(prev => ({ ...prev, map_embed_url: fromCoordinates }));
  };

  if (loading) {
    return (
      <AdminLayout>
        <div className="flex items-center justify-center h-64">
          <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-primary"></div>
        </div>
      </AdminLayout>
    );
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <div className="flex items-center justify-between">
          <div>
            <h1 className="text-3xl font-bold">Location & Map Settings</h1>
            <p className="text-muted-foreground mt-2">
              Manage event location and interactive map settings
            </p>
          </div>
          <Button onClick={handleSave} disabled={saving} cmsAction="write">
            <Save className="h-4 w-4 mr-2" />
            {saving ? "Saving..." : "Save Changes"}
          </Button>
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
          {/* Location Information */}
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center gap-2">
                <MapPin className="h-5 w-5" />
                Location Information
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div className="space-y-2">
                <Label htmlFor="event_location">Event Location Name</Label>
                <Input
                  id="event_location"
                  value={settings.event_location}
                  onChange={(e) =>
                    setSettings({ ...settings, event_location: e.target.value })
                  }
                  placeholder="Venue name"
                />
              </div>

              <div className="space-y-2">
                <Label htmlFor="contact_address">Full Address</Label>
                <Textarea
                  id="contact_address"
                  value={settings.contact_address}
                  onChange={(e) =>
                    setSettings({ ...settings, contact_address: e.target.value })
                  }
                  placeholder="Enter the complete address"
                  className="min-h-[80px]"
                />
              </div>

              <div className="space-y-2">
                <Label htmlFor="map_marker_title">Map Marker Title</Label>
                <Input
                  id="map_marker_title"
                  value={settings.map_marker_title}
                  onChange={(e) =>
                    setSettings({ ...settings, map_marker_title: e.target.value })
                  }
                  placeholder="Title shown on map marker"
                />
              </div>
            </CardContent>
          </Card>

          {/* Interactive Map */}
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center gap-2">
                <Map className="h-5 w-5" />
                Interactive Map
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <Alert>
                <Info className="h-4 w-4" />
                <AlertDescription>
                  Enter the verified venue coordinates or paste its Google Maps embed URL. An explicit URL takes priority over coordinates.
                </AlertDescription>
              </Alert>

              <div className="w-full h-64 bg-gray-100 rounded-lg border relative overflow-hidden">
                {preview ? <iframe src={preview} width="100%" height="100%" allowFullScreen
                  loading="lazy" referrerPolicy="no-referrer" title="Location Map" />
                  : <p className="p-6 text-muted-foreground">Add a location to preview the map.</p>}
              </div>

              {/* Manual Coordinates */}
              <div className="grid grid-cols-2 gap-4">
                <div className="space-y-2">
                  <Label htmlFor="map_latitude">Latitude</Label>
                  <Input
                    id="map_latitude"
                    type="number"
                    step="0.000001"
                    value={settings.map_latitude}
                    onChange={(e) =>
                      setSettings({ ...settings, map_latitude: e.target.value })
                    }
                    min="-90" max="90"
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="map_longitude">Longitude</Label>
                  <Input
                    id="map_longitude"
                    type="number"
                    step="0.000001"
                    value={settings.map_longitude}
                    onChange={(e) =>
                      setSettings({ ...settings, map_longitude: e.target.value })
                    }
                    min="-180" max="180"
                  />
                </div>
              </div>

              <div className="space-y-2">
                <Label htmlFor="map_zoom">Zoom Level (1-20)</Label>
                <Input
                  id="map_zoom"
                  type="number"
                  min="1"
                  max="20"
                  value={settings.map_zoom}
                  onChange={(e) =>
                    setSettings({ ...settings, map_zoom: e.target.value })
                  }
                  placeholder="15"
                />
              </div>

              <Button
                onClick={generateGoogleMapsEmbed}
                disabled={!fromCoordinates}
                variant="outline"
                className="w-full"
              >
                <Map className="h-4 w-4 mr-2" />
                Generate Embed URL
              </Button>
            </CardContent>
          </Card>
        </div>

        {/* Map Embed URL */}
        <Card>
          <CardHeader>
            <CardTitle>Generated Map Embed URL</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="space-y-2">
              <Label htmlFor="map_embed_url">Google Maps Embed URL</Label>
              <Textarea
                id="map_embed_url"
                value={settings.map_embed_url}
                onChange={(e) =>
                  setSettings({ ...settings, map_embed_url: e.target.value })
                }
                placeholder="Auto-generated from coordinates above, or paste custom embed URL"
                className="min-h-[100px] font-mono text-sm"
              />
            </div>

            <Alert>
              <Info className="h-4 w-4" />
              <AlertDescription>
                Use Generate Embed URL above or paste only the source address from your Google Maps embed code.
              </AlertDescription>
            </Alert>
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
};

export default AdminLocation;
